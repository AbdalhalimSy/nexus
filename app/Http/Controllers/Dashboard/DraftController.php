<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\EmailAccount;
use App\Models\EmailDraft;
use App\Security\AuditLogger;
use App\Services\Email\DraftService;
use App\Services\Email\MailOperationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DraftController extends Controller
{
    public function __construct(private readonly DraftService $drafts, private readonly AuditLogger $audit) {}

    private function rules(): array
    {
        return [
            'to' => ['nullable', 'string', 'max:5000'],
            'cc' => ['nullable', 'string', 'max:5000'],
            'bcc' => ['nullable', 'string', 'max:5000'],
            'subject' => ['nullable', 'string', 'max:900'],
            'body_text' => ['nullable', 'string', 'max:200000'],
            'reference' => ['nullable', 'array'],
            'reference.mode' => ['nullable', 'in:new,reply,reply_all,forward'],
            'reference.folder' => ['nullable', 'string', 'max:200'],
            'reference.uid' => ['nullable', 'integer', 'min:1'],
            'reference.include_attachments' => ['nullable', 'boolean'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['account' => ['nullable', 'uuid'], 'page' => ['nullable', 'integer', 'min:1']]);
        $ids = isset($data['account'])
            ? EmailAccount::where('uuid', $data['account'])->pluck('id')->all()
            : EmailAccount::pluck('id')->all();

        $page = $this->drafts->list($ids, null, (int) ($data['page'] ?? 1), 25);
        $page->getCollection()->load('agent:id,name');

        return response()->json([
            'data' => collect($page->items())->map(fn (EmailDraft $d) => $this->drafts->present($d)),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['account_id' => ['required', 'uuid']] + $this->rules());
        $account = EmailAccount::where('uuid', $data['account_id'])->firstOrFail();

        try {
            $draft = $this->drafts->create($account, $data);
        } catch (MailOperationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit->owner('mail', 'draft_created', 'success', ['draft' => $draft->uuid], $account);

        return response()->json(['data' => $this->drafts->present($draft->load('emailAccount'))], 201);
    }

    public function update(Request $request, EmailDraft $draft): JsonResponse
    {
        $data = $request->validate($this->rules());

        try {
            $draft = $this->drafts->update($draft, $data);
        } catch (MailOperationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->drafts->present($draft->load('emailAccount', 'agent'))]);
    }

    public function destroy(EmailDraft $draft): JsonResponse
    {
        $this->audit->owner('mail', 'draft_deleted', 'success', ['draft' => $draft->uuid], $draft->emailAccount);
        $draft->delete();

        return response()->json(['deleted' => true]);
    }
}
