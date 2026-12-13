<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\EmailAccount;
use App\Models\EmailDraft;
use App\Services\Approvals\SendExecutor;
use App\Services\Approvals\SendRequestService;
use App\Services\Approvals\SendWorkflowException;
use App\Services\Email\ComposeService;
use App\Services\Email\DraftService;
use App\Services\Email\MailOperationException;
use App\Services\Email\OutboundAttachmentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ComposeController extends Controller
{
    public function send(
        Request $request,
        ComposeService $compose,
        DraftService $drafts,
        OutboundAttachmentStore $store,
        SendRequestService $requests,
        SendExecutor $executor,
    ): JsonResponse {
        $maxKb = (int) ceil(config('nexus.mail.max_attachment_bytes') / 1024);

        $data = $request->validate([
            'account_id' => ['required', 'uuid'],
            'draft_id' => ['nullable', 'uuid'],
            'to' => ['nullable', 'string', 'max:5000'],
            'cc' => ['nullable', 'string', 'max:5000'],
            'bcc' => ['nullable', 'string', 'max:5000'],
            'subject' => ['nullable', 'string', 'max:900'],
            'body_text' => ['nullable', 'string', 'max:200000'],
            'mode' => ['nullable', 'in:new,reply,reply_all,forward'],
            'folder' => ['nullable', 'string', 'max:200'],
            'uid' => ['nullable', 'integer', 'min:1'],
            'include_attachments' => ['nullable', 'boolean'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:120', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:'.$maxKb],
        ]);

        $account = EmailAccount::where('uuid', $data['account_id'])->firstOrFail();

        try {
            if (! $account->isUsable() || $account->sendingDisabled()) {
                throw new MailOperationException('This account cannot send mail (inactive, disconnected or sending disabled).');
            }

            $attachments = [];
            foreach ($request->file('attachments', []) as $file) {
                $attachments[] = $store->store($file->getClientOriginalName(), (string) $file->getMimeType(), (string) file_get_contents($file->getRealPath()));
            }

            $draft = null;
            if (! empty($data['draft_id'])) {
                $draft = EmailDraft::where('uuid', $data['draft_id'])->where('email_account_id', $account->id)->firstOrFail();
                [$input, $reference] = $drafts->toComposeInput($draft);
                // The dashboard edits and shows only the plain-text body. An agent may have stored
                // HTML in the draft; never send content the owner did not see.
                $input['body_html'] = null;
            } else {
                $input = $data;
                $mode = $data['mode'] ?? 'new';
                $reference = $mode === 'new' ? null : ['mode' => $mode, 'folder' => $data['folder'] ?? '', 'uid' => (int) ($data['uid'] ?? 0), 'include_attachments' => (bool) ($data['include_attachments'] ?? false)];
            }

            $payload = $compose->buildPayload($account, $input, $reference, $attachments);
            $sendRequest = $requests->createFromOwner($request->user(), $account, $payload, $data['idempotency_key']);
            $sendRequest = $executor->execute($sendRequest, 'owner');

            if ($draft && $sendRequest->status === 'sent') {
                $draft->delete();
            }
        } catch (MailOperationException|SendWorkflowException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $requests->present($sendRequest),
            'message' => match ($sendRequest->status) {
                'sent' => 'Message sent.',
                'uncertain' => 'Delivery outcome is uncertain. Check the Sent folder before retrying.',
                default => 'Delivery failed: '.$sendRequest->last_error,
            },
        ], $sendRequest->status === 'sent' ? 200 : 422);
    }
}
