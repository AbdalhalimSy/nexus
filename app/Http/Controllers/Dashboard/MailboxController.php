<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\EmailAccount;
use App\Security\AuditLogger;
use App\Security\EmailHtmlSanitizer;
use App\Services\Email\MailOperationException;
use App\Services\Email\MailReader;
use App\Services\Email\OutboundAttachmentStore;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class MailboxController extends Controller
{
    public function __construct(
        private readonly MailReader $reader,
        private readonly AuditLogger $audit,
    ) {}

    private function usable(EmailAccount $account): void
    {
        if (! $account->isUsable()) {
            throw new MailOperationException('This account is not active or has no credentials.');
        }
    }

    private function run(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (MailOperationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function folders(EmailAccount $account): JsonResponse
    {
        return $this->run(function () use ($account) {
            $this->usable($account);

            return ['data' => $this->reader->folders($account)];
        });
    }

    public function messages(Request $request, EmailAccount $account): JsonResponse
    {
        $data = $request->validate([
            'folder' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
            'query' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'string', 'max:200'],
            'subject' => ['nullable', 'string', 'max:200'],
            'since' => ['nullable', 'date'],
            'before' => ['nullable', 'date'],
            'unseen' => ['nullable', 'boolean'],
            'flagged' => ['nullable', 'boolean'],
        ]);

        return $this->run(function () use ($account, $data) {
            $this->usable($account);

            return $this->reader->listMessages($account, $data['folder'] ?? 'INBOX', (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25), $data);
        });
    }

    public function unified(Request $request): JsonResponse
    {
        $data = $request->validate(['unseen' => ['nullable', 'boolean'], 'query' => ['nullable', 'string', 'max:200']]);
        $per = (int) config('nexus.mail.unified_per_account');
        $messages = [];
        $errors = [];

        foreach (EmailAccount::where('status', 'active')->get() as $account) {
            if (! $account->isUsable()) {
                continue;
            }
            try {
                $result = $this->reader->listMessages($account, 'INBOX', 1, $per, $data);
                foreach ($result['messages'] as $m) {
                    $messages[] = $m + ['account_id' => $account->uuid, 'account_name' => $account->name, 'account_email' => $account->email_address];
                }
            } catch (MailOperationException $e) {
                $errors[] = ['account_id' => $account->uuid, 'account_email' => $account->email_address, 'error' => $e->getMessage()];
            }
        }

        usort($messages, fn ($a, $b) => (strtotime((string) $b['date']) ?: 0) <=> (strtotime((string) $a['date']) ?: 0));

        return response()->json(['messages' => $messages, 'errors' => $errors, 'per_account' => $per]);
    }

    public function show(Request $request, EmailAccount $account, EmailHtmlSanitizer $sanitizer, SettingsService $settings): JsonResponse
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'max:200'],
            'uid' => ['required', 'integer', 'min:1'],
            'remote_images' => ['nullable', 'boolean'],
            'mark_seen' => ['nullable', 'boolean'],
        ]);

        return $this->run(function () use ($account, $data, $sanitizer, $settings) {
            $this->usable($account);
            $detail = $this->reader->read($account, $data['folder'], (int) $data['uid'], (bool) ($data['mark_seen'] ?? true));

            $allowRemote = (bool) ($data['remote_images'] ?? false) || ! $settings->get('block_remote_images');
            $rawHtml = $detail['html'];
            $detail['has_remote_images'] = $rawHtml ? $sanitizer->hasRemoteImages($rawHtml) : false;
            $detail['html'] = $rawHtml ? $sanitizer->sanitize($rawHtml, $allowRemote) : null;
            $detail['remote_images_loaded'] = $allowRemote;

            $this->audit->owner('mail', 'message_read', 'success', ['folder' => $data['folder'], 'uid' => (int) $data['uid']], $account);

            return ['data' => $detail];
        });
    }

    public function thread(Request $request, EmailAccount $account): JsonResponse
    {
        $data = $request->validate(['folder' => ['required', 'string', 'max:200'], 'uid' => ['required', 'integer', 'min:1']]);

        return $this->run(function () use ($account, $data) {
            $this->usable($account);

            return ['data' => $this->reader->thread($account, $data['folder'], (int) $data['uid'])];
        });
    }

    public function attachment(Request $request, EmailAccount $account, OutboundAttachmentStore $store): Response
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'max:200'],
            'uid' => ['required', 'integer', 'min:1'],
            'index' => ['required', 'integer', 'min:0', 'max:200'],
        ]);

        try {
            $this->usable($account);
            $file = $this->reader->attachment($account, $data['folder'], (int) $data['uid'], (int) $data['index'], (int) config('nexus.mail.max_attachment_bytes') * 3);
        } catch (MailOperationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit->owner('mail', 'attachment_downloaded', 'success', ['folder' => $data['folder'], 'uid' => (int) $data['uid'], 'index' => (int) $data['index']], $account);

        $filename = $store->safeFilename($file['filename']);
        $fallback = preg_replace('/[^\x20-\x7E]|%/', '_', $filename) ?: 'attachment';

        // Always force download with a generic type: attachment bytes are never rendered inline on our origin.
        return response($file['contents'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function flags(Request $request, EmailAccount $account): JsonResponse
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'max:200'],
            'uid' => ['required', 'integer', 'min:1'],
            'seen' => ['required', 'boolean'],
        ]);

        return $this->run(function () use ($account, $data) {
            $this->usable($account);
            $this->reader->setSeen($account, $data['folder'], (int) $data['uid'], (bool) $data['seen']);
            $this->audit->owner('mail', $data['seen'] ? 'mark_read' : 'mark_unread', 'success', ['folder' => $data['folder'], 'uid' => (int) $data['uid']], $account);

            return ['ok' => true];
        });
    }

    public function move(Request $request, EmailAccount $account): JsonResponse
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'max:200'],
            'uid' => ['required', 'integer', 'min:1'],
            'destination' => ['required', 'string', 'max:200'],
        ]);

        return $this->run(function () use ($account, $data) {
            $this->usable($account);
            $uid = $this->reader->move($account, $data['folder'], (int) $data['uid'], $data['destination']);
            $this->audit->owner('mail', 'message_moved', 'success', ['folder' => $data['folder'], 'uid' => (int) $data['uid'], 'destination' => $data['destination']], $account);

            return ['ok' => true, 'new_uid' => $uid];
        });
    }
}
