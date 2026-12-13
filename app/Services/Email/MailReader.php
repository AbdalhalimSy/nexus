<?php

namespace App\Services\Email;

use App\Models\EmailAccount;
use App\Services\Email\Imap\ImapClientFactory;
use Carbon\Carbon;
use DirectoryTree\ImapEngine\BodyStructurePart;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;
use DirectoryTree\ImapEngine\Support\BodyPartDecoder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * On-demand, bounded IMAP read operations. Every public method opens one
 * connection, performs a bounded amount of work and disconnects; nothing is
 * synchronised in the background. Authorization is the caller's responsibility.
 */
class MailReader
{
    private const SPECIAL_USE = ['\\sent' => 'sent', '\\drafts' => 'drafts', '\\trash' => 'trash', '\\junk' => 'junk', '\\archive' => 'archive', '\\all' => 'all', '\\flagged' => 'flagged'];

    public function __construct(
        private readonly ImapClientFactory $clients,
        private readonly MessageFormatter $formatter,
    ) {}

    public static function validateFolder(string $folder): string
    {
        $folder = trim($folder);
        if ($folder === '' || mb_strlen($folder) > 200 || preg_match('/[\x00-\x1F\x7F]/', $folder)) {
            throw new MailOperationException('Invalid folder name.');
        }

        return $folder;
    }

    private static function searchValue(string $value): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? ''), 0, 200);
    }

    /**
     * @template T
     *
     * @param  callable(Mailbox): T  $callback
     * @return T
     */
    public function withMailbox(EmailAccount $account, callable $callback): mixed
    {
        $mailbox = $this->clients->connect($account);

        try {
            return $callback($mailbox);
        } catch (MailOperationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new MailOperationException($this->describe($e));
        } finally {
            $mailbox->disconnect();
        }
    }

    public function testConnection(EmailAccount $account): array
    {
        return $this->withMailbox($account, function (Mailbox $mailbox) {
            $capabilities = $mailbox->capabilities();
            $inbox = $mailbox->inbox();
            $status = $inbox->status();

            return [
                'capabilities' => array_values(array_slice($capabilities, 0, 40)),
                'inbox_messages' => (int) ($status['MESSAGES'] ?? 0),
                'inbox_unseen' => (int) ($status['UNSEEN'] ?? 0),
                'folders' => $this->mapFolders($mailbox),
            ];
        });
    }

    public function folders(EmailAccount $account): array
    {
        return $this->withMailbox($account, fn (Mailbox $mailbox) => $this->mapFolders($mailbox));
    }

    private function mapFolders(Mailbox $mailbox): array
    {
        return $mailbox->folders()->get()
            ->take(300)
            ->map(function (FolderInterface $folder) {
                $flags = array_map('strtolower', $folder->flags());
                $special = null;
                foreach (self::SPECIAL_USE as $flag => $name) {
                    if (in_array($flag, $flags, true)) {
                        $special = $name;
                        break;
                    }
                }
                if ($special === null && strcasecmp($folder->path(), 'INBOX') === 0) {
                    $special = 'inbox';
                }

                return [
                    'path' => $folder->path(),
                    'name' => $folder->name(),
                    'delimiter' => $folder->delimiter(),
                    'special_use' => $special,
                    'selectable' => ! in_array('\\noselect', $flags, true),
                ];
            })
            ->values()
            ->all();
    }

    public function listMessages(EmailAccount $account, string $folder, int $page = 1, int $perPage = 25, array $filters = []): array
    {
        $folder = self::validateFolder($folder);
        $perPage = max(1, min($perPage, (int) config('nexus.mail.list_max_per_page')));
        $page = max(1, min($page, 10_000));

        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $page, $perPage, $filters) {
            $query = $this->summaryQuery($mailbox->folders()->findOrFail($folder));
            $this->applyFilters($query, $filters);

            $messages = $query->limit($perPage, $page)->get();

            return [
                'folder' => $folder,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $messages->total(),
                // Servers answer FETCH in ascending order even when the page holds the newest UIDs,
                // so order the page newest first here.
                'messages' => $messages->map(fn (MessageInterface $m) => $this->formatter->summary($m, $folder))
                    ->sortByDesc(fn (array $m) => [strtotime((string) ($m['date'] ?? '')) ?: 0, $m['uid'] ?? 0])
                    ->values()->all(),
            ];
        });
    }

    public function search(EmailAccount $account, string $folder, array $criteria, int $page = 1, int $perPage = 25): array
    {
        return $this->listMessages($account, $folder, $page, $perPage, $criteria);
    }

    private function summaryQuery(FolderInterface $folder): MessageQueryInterface
    {
        return $folder->messages()
            ->withHeaders()
            ->withFlags()
            ->withSize()
            ->withBodyStructure()
            ->withoutBody()
            ->leaveUnread()
            ->setFetchOrderDesc();
    }

    private function applyFilters(MessageQueryInterface $query, array $filters): void
    {
        $text = isset($filters['query']) ? self::searchValue((string) $filters['query']) : '';
        if ($text !== '') {
            $query->text($text);
        }
        foreach (['from', 'to', 'subject', 'body'] as $field) {
            $value = isset($filters[$field]) ? self::searchValue((string) $filters[$field]) : '';
            if ($value !== '') {
                $query->{$field}($value);
            }
        }
        if (! empty($filters['since'])) {
            $query->since(Carbon::parse($filters['since']));
        }
        if (! empty($filters['before'])) {
            $query->before(Carbon::parse($filters['before']));
        }
        if (! empty($filters['unseen'])) {
            $query->unseen();
        }
        if (! empty($filters['flagged'])) {
            $query->flagged();
        }
        if (! empty($filters['has_attachments'])) {
            // IMAP has no portable attachment search; approximate with multipart content types.
            $query->header('Content-Type', 'multipart/mixed');
        }
    }

    public function findMessage(Mailbox $mailbox, string $folder, int $uid): MessageInterface
    {
        $message = $this->summaryQuery($mailbox->folders()->findOrFail(self::validateFolder($folder)))->find($uid);

        if (! $message) {
            throw new MailOperationException('Message not found.');
        }

        return $message;
    }

    /**
     * @return array<string, mixed> includes raw (unsanitized) html under "html"; callers must sanitize before display
     */
    public function read(EmailAccount $account, string $folder, int $uid, bool $markSeen = false): array
    {
        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid, $markSeen) {
            $message = $this->findMessage($mailbox, $folder, $uid);
            $detail = $this->detail($message, $folder);

            if ($markSeen && ! $detail['seen']) {
                $message->markSeen();
                $detail['seen'] = true;
            }

            return $detail;
        });
    }

    public function detail(MessageInterface $message, string $folder): array
    {
        $summary = $this->formatter->summary($message, $folder);
        $structure = $message->bodyStructure();

        $text = null;
        $html = null;
        if ($structure) {
            if ($part = $structure->text()) {
                $text = $this->decodeTextPart($message, $part);
            }
            if ($part = $structure->html()) {
                $html = $this->decodeTextPart($message, $part);
            }
        }

        if (($text === null || trim($text) === '') && $html !== null) {
            $text = $this->formatter->htmlToText($html);
        }

        return $summary + [
            'cc' => $this->formatter->addresses($message->cc()),
            'bcc' => $this->formatter->addresses($message->bcc()),
            'reply_to' => $this->formatter->address($message->replyTo()),
            'in_reply_to' => $this->formatter->headerValue($message, 'In-Reply-To'),
            'references' => $this->formatter->headerValue($message, 'References'),
            'text' => $text,
            'html' => $html,
            'attachments' => array_map(fn ($a) => array_diff_key($a, ['part' => true]), $this->formatter->attachmentParts($message)),
        ];
    }

    private function decodeTextPart(MessageInterface $message, BodyStructurePart $part): ?string
    {
        $limit = 3 * 1024 * 1024;
        if (($part->size() ?? 0) > $limit) {
            return '[Body part too large to display ('.number_format($part->size()).' bytes)]';
        }

        return BodyPartDecoder::text($part, $message->bodyPart($part->partNumber()));
    }

    public function thread(EmailAccount $account, string $folder, int $uid): array
    {
        $max = (int) config('nexus.mail.thread_max_messages');

        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid, $max) {
            $root = $this->findMessage($mailbox, $folder, $uid);

            $ids = [];
            foreach ([$root->messageId(), $this->formatter->headerValue($root, 'In-Reply-To'), $this->formatter->headerValue($root, 'References')] as $value) {
                if ($value && preg_match_all('/<[^<>\s]{1,250}>/', $value, $m)) {
                    array_push($ids, ...$m[0]);
                } elseif ($value && ! str_contains($value, '<')) {
                    $ids[] = '<'.trim($value).'>';
                }
            }
            $ids = array_slice(array_values(array_unique($ids)), -10);

            $collected = new Collection;
            $collected->put($folder.':'.$uid, $this->formatter->summary($root, $folder));

            foreach ($ids as $id) {
                if ($collected->count() >= $max) {
                    break;
                }
                foreach ([['Message-ID', $id], ['References', $id], ['In-Reply-To', $id]] as [$header, $value]) {
                    $matches = $this->summaryQuery($mailbox->folders()->findOrFail($folder))
                        ->header($header, $value)
                        ->limit($max)
                        ->get();
                    foreach ($matches as $match) {
                        $collected->put($folder.':'.$match->uid(), $this->formatter->summary($match, $folder));
                    }
                }
            }

            return [
                'folder' => $folder,
                'root_uid' => $uid,
                'messages' => $collected->sortBy(fn ($m) => strtotime((string) ($m['date'] ?? '')) ?: 0)->take($max)->values()->all(),
                'note' => 'Thread reconstructed from Message-ID/References headers within this folder; replies stored in other folders (e.g. Sent) are listed only if searched there.',
            ];
        });
    }

    public function attachments(EmailAccount $account, string $folder, int $uid): array
    {
        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid) {
            $message = $this->findMessage($mailbox, $folder, $uid);

            return array_map(fn ($a) => array_diff_key($a, ['part' => true]), $this->formatter->attachmentParts($message));
        });
    }

    /**
     * @return array{filename: string, content_type: string, size: int, contents: string}
     */
    public function attachment(EmailAccount $account, string $folder, int $uid, int $index, int $maxBytes): array
    {
        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid, $index, $maxBytes) {
            $message = $this->findMessage($mailbox, $folder, $uid);

            return $this->fetchAttachment($message, $index, $maxBytes);
        });
    }

    public function fetchAttachment(MessageInterface $message, int $index, int $maxBytes): array
    {
        $parts = $this->formatter->attachmentParts($message);
        $meta = collect($parts)->firstWhere('index', $index);
        if (! $meta) {
            throw new MailOperationException('Attachment not found.');
        }
        // Encoded size is ~4/3 of the decoded size for base64.
        if (($meta['size'] ?? 0) > (int) ceil($maxBytes * 1.37) + 1024) {
            throw new MailOperationException('Attachment exceeds the size limit of '.number_format($maxBytes).' bytes.');
        }

        $part = $message->bodyStructure()->find($meta['part']);
        if (! $part instanceof BodyStructurePart) {
            throw new MailOperationException('Attachment not found.');
        }

        $contents = BodyPartDecoder::binary($part, $message->bodyPart($part->partNumber())) ?? '';
        if (strlen($contents) > $maxBytes) {
            throw new MailOperationException('Attachment exceeds the size limit of '.number_format($maxBytes).' bytes.');
        }

        return [
            'filename' => $meta['filename'],
            'content_type' => $meta['content_type'],
            'size' => strlen($contents),
            'contents' => $contents,
        ];
    }

    public function setSeen(EmailAccount $account, string $folder, int $uid, bool $seen): void
    {
        $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid, $seen) {
            $message = $this->findMessage($mailbox, $folder, $uid);
            $seen ? $message->markSeen() : $message->unmarkSeen();
        });
    }

    public function move(EmailAccount $account, string $folder, int $uid, string $target): ?int
    {
        $target = self::validateFolder($target);

        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid, $target) {
            if (! $mailbox->folders()->find($target)) {
                throw new MailOperationException('Destination folder does not exist.');
            }
            $message = $this->findMessage($mailbox, $folder, $uid);
            if (! in_array('MOVE', $mailbox->capabilities(), true)) {
                throw new MailOperationException('This IMAP server does not support the MOVE extension; moving is unavailable to avoid unsafe delete+expunge.');
            }

            return $message->move($target);
        });
    }

    /**
     * Fetch the reply/forward context of an original message (headers + body + optional attachments).
     */
    public function originalForCompose(EmailAccount $account, string $folder, int $uid, bool $withAttachments, int $maxAttachmentBytes): array
    {
        return $this->withMailbox($account, function (Mailbox $mailbox) use ($folder, $uid, $withAttachments, $maxAttachmentBytes) {
            $message = $this->findMessage($mailbox, $folder, $uid);
            $detail = $this->detail($message, $folder);
            $detail['attachment_contents'] = [];

            if ($withAttachments) {
                foreach ($this->formatter->attachmentParts($message) as $meta) {
                    $detail['attachment_contents'][] = $this->fetchAttachment($message, $meta['index'], $maxAttachmentBytes);
                }
            }

            return $detail;
        });
    }

    private function describe(Throwable $e): string
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'does not exist') || str_contains(strtolower($message), 'nonexistent') || str_contains($message, 'not found') => 'Folder or message not found.',
            str_contains(strtolower($message), 'timed out') => 'The mail server timed out.',
            default => 'The mail server rejected or failed the operation.',
        };
    }
}
