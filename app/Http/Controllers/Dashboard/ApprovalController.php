<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\SendRequest;
use App\Security\EmailHtmlSanitizer;
use App\Services\Approvals\SendExecutor;
use App\Services\Approvals\SendRequestService;
use App\Services\Approvals\SendWorkflowException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalController extends Controller
{
    public function __construct(
        private readonly SendRequestService $requests,
        private readonly SendExecutor $executor,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected,cancelled,expired,sending,sent,failed,uncertain,open,all'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $this->requests->sweep();

        $status = $data['status'] ?? 'open';
        $page = SendRequest::query()
            ->with('agent:id,uuid,name', 'emailAccount:id,uuid,email_address,name')
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['pending', 'approved', 'sending', 'uncertain', 'failed']))
            ->when(! in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (SendRequest $r) => $this->presentRow($r)),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => SendRequest::selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status'),
        ]);
    }

    public function show(SendRequest $sendRequest, EmailHtmlSanitizer $sanitizer): JsonResponse
    {
        $sendRequest->load('agent:id,uuid,name', 'emailAccount:id,uuid,email_address,name', 'attempts', 'approver:id,name');
        $payload = $sendRequest->payload;

        return response()->json(['data' => $this->presentRow($sendRequest) + [
            'payload_hash' => $sendRequest->payload_hash,
            'approved_payload_hash' => $sendRequest->approved_payload_hash,
            'approver' => $sendRequest->approver?->name,
            'message' => [
                'from' => $payload['from'],
                'to' => $payload['to'],
                'cc' => $payload['cc'],
                'bcc' => $payload['bcc'],
                'subject' => $payload['subject'],
                'text' => $payload['text'],
                'html' => $payload['html'] ? $sanitizer->sanitize($payload['html']) : null,
                'in_reply_to' => $payload['in_reply_to'],
                'message_id' => $payload['message_id'],
                'attachments' => $payload['attachments'],
                'context' => $payload['context'] ?? null,
            ],
            'attempts' => $sendRequest->attempts->map(fn ($a) => [
                'number' => $a->attempt_number,
                'triggered_by' => $a->triggered_by,
                'outcome' => $a->outcome,
                'error' => $a->error,
                'smtp_response' => $a->smtp_response,
                'started_at' => $a->started_at?->toIso8601String(),
                'finished_at' => $a->finished_at?->toIso8601String(),
            ]),
        ]]);
    }

    public function approve(Request $request, SendRequest $sendRequest): JsonResponse
    {
        $data = $request->validate([
            'payload_hash' => ['required', 'string', 'size:64'],
            'send_now' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $sendRequest = $this->requests->approve($sendRequest, $request->user(), $data['payload_hash'], $data['note'] ?? null);
            if ($data['send_now'] ?? true) {
                $sendRequest = $this->executor->execute($sendRequest, 'owner');
            }
        } catch (SendWorkflowException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->requests->present($sendRequest)]);
    }

    public function reject(Request $request, SendRequest $sendRequest): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $sendRequest = $this->requests->reject($sendRequest, $data['note'] ?? null);
        } catch (SendWorkflowException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->requests->present($sendRequest)]);
    }

    public function send(SendRequest $sendRequest): JsonResponse
    {
        try {
            $sendRequest = $this->executor->execute($sendRequest, 'owner');
        } catch (SendWorkflowException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->requests->present($sendRequest)]);
    }

    public function rearm(Request $request, SendRequest $sendRequest): JsonResponse
    {
        $data = $request->validate(['confirm_not_delivered' => ['required', 'boolean']]);

        try {
            $sendRequest = $this->requests->rearm($sendRequest, $request->user(), (bool) $data['confirm_not_delivered']);
        } catch (SendWorkflowException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->requests->present($sendRequest)]);
    }

    private function presentRow(SendRequest $r): array
    {
        return $this->requests->present($r) + [
            'agent' => $r->agent ? ['id' => $r->agent->uuid, 'name' => $r->agent->name] : null,
            'account' => $r->emailAccount ? ['id' => $r->emailAccount->uuid, 'email' => $r->emailAccount->email_address, 'name' => $r->emailAccount->name] : null,
            'recipients_count' => count($r->payload['to'] ?? []) + count($r->payload['cc'] ?? []) + count($r->payload['bcc'] ?? []),
            'attachments_count' => count($r->payload['attachments'] ?? []),
        ];
    }
}
