<?php

namespace App\Services\Email;

use App\Models\EmailAccount;
use App\Security\EmailHtmlSanitizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Normalizes and validates outgoing message input into a canonical send payload.
 */
class ComposeService
{
    public const MODES = ['new', 'reply', 'reply_all', 'forward'];

    public function __construct(
        private readonly MailReader $reader,
        private readonly OutboundAttachmentStore $attachments,
        private readonly MessageFormatter $formatter,
    ) {}

    /**
     * @param  array{mode?: string, folder?: string, uid?: int, include_attachments?: bool}|null  $reference
     * @param  list<array>  $attachments  already-stored attachment metadata
     */
    public function buildPayload(EmailAccount $account, array $input, ?array $reference = null, array $attachments = []): array
    {
        $mode = $reference['mode'] ?? 'new';
        if (! in_array($mode, self::MODES, true)) {
            throw new MailOperationException('Invalid compose mode.');
        }

        $to = $this->recipients($input['to'] ?? []);
        $cc = $this->recipients($input['cc'] ?? []);
        $bcc = $this->recipients($input['bcc'] ?? []);
        $subject = $this->header((string) ($input['subject'] ?? ''));
        $text = (string) ($input['body_text'] ?? $input['text'] ?? '');
        $html = isset($input['body_html']) && $input['body_html'] !== '' ? (string) $input['body_html'] : null;
        if ($html !== null) {
            // Sanitize before hashing: the approval screen and the SMTP send then use identical HTML,
            // with no scripts, remote images or CSS fetches that the reviewer could not see.
            $html = trim(app(EmailHtmlSanitizer::class)->sanitize($html));
            $html = $html === '' ? null : $html;
        }
        $inReplyTo = null;
        $references = null;
        $context = ['mode' => $mode];

        if ($mode !== 'new') {
            $folder = MailReader::validateFolder((string) ($reference['folder'] ?? ''));
            $uid = (int) ($reference['uid'] ?? 0);
            if ($uid < 1) {
                throw new MailOperationException('A valid original message uid is required for replies and forwards.');
            }
            $withAttachments = $mode === 'forward' && (bool) ($reference['include_attachments'] ?? false);
            $original = $this->reader->originalForCompose($account, $folder, $uid, $withAttachments, (int) config('nexus.mail.max_attachment_bytes'));
            $context += ['source_folder' => $folder, 'source_uid' => $uid];

            if ($mode === 'forward') {
                $subject = $subject !== '' ? $subject : $this->prefix('Fwd:', $original['subject'] ?? '');
                $text = rtrim($text)."\n\n".$this->forwardBlock($original);
                foreach ($original['attachment_contents'] as $file) {
                    $attachments[] = $this->attachments->store($file['filename'], $file['content_type'], $file['contents']);
                }
            } else {
                $replyTarget = $original['reply_to'] ?? $original['from'] ?? null;
                if ($to === [] && $replyTarget) {
                    $to = [$replyTarget];
                }
                if ($mode === 'reply_all') {
                    $own = strtolower($account->email_address);
                    $existing = array_map(fn ($a) => strtolower($a['email']), $to);
                    foreach (array_merge($original['to'] ?? [], $original['cc'] ?? []) as $addr) {
                        $email = strtolower($addr['email'] ?? '');
                        if ($email !== '' && $email !== $own && ! in_array($email, $existing, true)) {
                            $cc[] = ['email' => $email, 'name' => $addr['name'] ?? null];
                            $existing[] = $email;
                        }
                    }
                }
                $subject = $subject !== '' ? $subject : $this->prefix('Re:', $original['subject'] ?? '');
                $text = rtrim($text)."\n\n".$this->quoteBlock($original);
                if (! empty($original['message_id'])) {
                    $id = '<'.trim($original['message_id'], '<> ').'>';
                    $inReplyTo = $id;
                    $references = trim(($original['references'] ?? '').' '.$id);
                }
            }
        }

        $this->assertRecipients($to, $cc, $bcc);

        $maxBody = (int) config('nexus.mail.max_body_chars');
        if (mb_strlen($text) > $maxBody || ($html !== null && mb_strlen($html) > $maxBody)) {
            throw new MailOperationException('Message body exceeds '.number_format($maxBody).' characters.');
        }

        $total = array_sum(array_column($attachments, 'size'));
        if ($total > (int) config('nexus.mail.max_total_outbound_attachment_bytes')) {
            throw new MailOperationException('Total attachment size exceeds the outbound limit.');
        }

        $domain = Str::after($account->email_address, '@') ?: 'nexus.local';

        return [
            'account_id' => $account->uuid,
            'from' => $account->fromAddress(),
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'reply_to' => null,
            'subject' => $subject,
            'text' => $text,
            'html' => $html,
            'in_reply_to' => $inReplyTo,
            'references' => $references !== null ? Str::limit($references, 3900, '') : null,
            'attachments' => array_values($attachments),
            'message_id' => '<'.Str::uuid()->toString().'.nexus@'.$domain.'>',
            'context' => $context,
        ];
    }

    /**
     * @return list<array{email: string, name: ?string}>
     */
    public function recipients(mixed $input): array
    {
        if (is_string($input)) {
            $input = array_filter(array_map('trim', preg_split('/[,;]/', $input) ?: []));
        }
        if (! is_array($input)) {
            throw new MailOperationException('Recipients must be a list.');
        }

        $result = [];
        foreach ($input as $entry) {
            if (is_array($entry)) {
                $email = (string) ($entry['email'] ?? '');
                $name = isset($entry['name']) ? (string) $entry['name'] : null;
            } else {
                try {
                    $parsed = Address::create((string) $entry);
                } catch (Throwable) {
                    throw new MailOperationException('Invalid recipient address: '.Str::limit((string) $entry, 80));
                }
                $email = $parsed->getAddress();
                $name = $parsed->getName() ?: null;
            }

            $email = strtolower(trim($email));
            if (preg_match('/[\r\n\x00]/', $email.(string) $name) || strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new MailOperationException('Invalid recipient address: '.Str::limit($email, 80));
            }
            $result[] = ['email' => $email, 'name' => $name !== null ? mb_substr($this->header($name), 0, 120) : null];
        }

        return $result;
    }

    private function assertRecipients(array $to, array $cc, array $bcc): void
    {
        $count = count($to) + count($cc) + count($bcc);
        if (count($to) === 0 && $count === 0) {
            throw new MailOperationException('At least one recipient is required.');
        }
        if ($count > (int) config('nexus.mail.max_recipients')) {
            throw new MailOperationException('Too many recipients (max '.config('nexus.mail.max_recipients').').');
        }
    }

    private function header(string $value): string
    {
        return mb_substr(trim(preg_replace('/[\r\n\x00-\x08\x0B\x0C\x0E-\x1F]+/u', ' ', $value) ?? ''), 0, 900);
    }

    private function prefix(string $prefix, string $subject): string
    {
        return preg_match('/^'.preg_quote($prefix, '/').'/i', trim($subject)) ? $this->header($subject) : $this->header($prefix.' '.$subject);
    }

    private function quoteBlock(array $original): string
    {
        $from = $this->displayAddress($original['from'] ?? null) ?: 'unknown sender';
        $date = $this->humanDate($original['date'] ?? null);
        $body = $this->formatter->truncate($original['text'] ?? '', 20_000)['text'];
        $quoted = implode("\n", array_map(fn ($line) => '> '.$line, explode("\n", str_replace("\r\n", "\n", $body))));

        return ($date !== '' ? "On {$date}, {$from} wrote:" : "{$from} wrote:")."\n{$quoted}";
    }

    /** "Daniel Okafor <daniel@example.com>", or the bare address when there is no name. */
    private function displayAddress(?array $address): string
    {
        $email = (string) ($address['email'] ?? '');
        $name = trim((string) ($address['name'] ?? ''));

        return $name !== '' && $email !== '' ? "{$name} <{$email}>" : $email;
    }

    /** The sender's local time in the format mail clients use: "Sun, Dec 13, 2026 at 5:28 AM". */
    private function humanDate(?string $date): string
    {
        if (! $date) {
            return '';
        }
        try {
            return Carbon::parse($date)->format('D, M j, Y \\a\\t g:i A');
        } catch (Throwable) {
            return $date;
        }
    }

    private function forwardBlock(array $original): string
    {
        $fmt = fn ($list) => implode(', ', array_map(fn ($a) => $a['email'], $list ?? []));
        $body = $this->formatter->truncate($original['text'] ?? '', 40_000)['text'];

        return "---------- Forwarded message ----------\n"
            .'From: '.$this->displayAddress($original['from'] ?? null)."\n"
            .'Date: '.$this->humanDate($original['date'] ?? null)."\n"
            .'Subject: '.($original['subject'] ?? '')."\n"
            .'To: '.$fmt($original['to'] ?? [])."\n\n"
            .$body;
    }
}
