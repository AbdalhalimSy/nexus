<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AgentAccountPermission;
use App\Models\EmailAccount;
use App\Security\AuditLogger;
use App\Security\HostGuard;
use App\Security\UnsafeHostException;
use App\Services\Email\AccountService;
use App\Services\Email\Providers\ProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly HostGuard $hostGuard,
        private readonly AuditLogger $audit,
    ) {}

    public function providers(ProviderRegistry $registry): JsonResponse
    {
        return response()->json([
            'providers' => $registry->describe(),
            'imap_ports' => $this->hostGuard->imapPorts(),
            'smtp_ports' => $this->hostGuard->smtpPorts(),
            'allow_plaintext' => $this->hostGuard->allowPrivateHosts(),
        ]);
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => EmailAccount::withCount('permissions')->orderBy('name')->get()
                ->map(fn (EmailAccount $a) => $this->accounts->present($a) + ['agents_count' => $a->permissions_count]),
        ]);
    }

    public function show(EmailAccount $account): JsonResponse
    {
        $account->load('permissions.agent:id,uuid,name,status');

        return response()->json([
            'data' => $this->accounts->present($account, detailed: true) + [
                'agents' => $account->permissions->map(fn ($p) => [
                    'id' => $p->agent->uuid,
                    'name' => $p->agent->name,
                    'status' => $p->agent->status,
                    'abilities' => collect(AgentAccountPermission::ABILITIES)->filter(fn ($ab) => $p->{$ab})->values(),
                ])->values(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $account = $this->accounts->create($data);

        return response()->json(['data' => $this->accounts->present($account, detailed: true)], 201);
    }

    public function update(Request $request, EmailAccount $account): JsonResponse
    {
        $data = $this->validated($request, $account);
        $account = $this->accounts->update($account, $data);

        return response()->json(['data' => $this->accounts->present($account, detailed: true)]);
    }

    public function testImap(EmailAccount $account): JsonResponse
    {
        return response()->json($this->accounts->testImap($account));
    }

    public function testSmtp(EmailAccount $account): JsonResponse
    {
        return response()->json($this->accounts->testSmtp($account));
    }

    public function disconnect(EmailAccount $account): JsonResponse
    {
        $this->accounts->disconnect($account);

        return response()->json(['data' => $this->accounts->present($account->refresh(), detailed: true)]);
    }

    public function enable(Request $request, EmailAccount $account): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,disabled']]);
        if ($data['status'] === 'active' && ! $account->hasCredentials()) {
            throw ValidationException::withMessages(['status' => 'Reconnect the account (add credentials) before enabling it.']);
        }
        $account->status = $data['status'];
        $account->save();
        $this->audit->owner('account', 'account_'.$data['status'], 'success', ['account' => $account->uuid], $account, 'warning');

        return response()->json(['data' => $this->accounts->present($account, detailed: true)]);
    }

    public function destroy(Request $request, EmailAccount $account): JsonResponse
    {
        $request->validate(['confirm' => ['required', Rule::in([$account->email_address])]]);

        if ($account->sendRequests()->exists()) {
            throw ValidationException::withMessages(['confirm' => 'This account has send history. Disconnect it instead to preserve the audit trail.']);
        }

        $uuid = $account->uuid;
        $account->delete();
        $this->audit->owner('account', 'account_deleted', 'success', ['account' => $uuid], severity: 'warning');

        return response()->json(['deleted' => true]);
    }

    private function validated(Request $request, ?EmailAccount $account): array
    {
        $isImap = ! $account || $account->provider === 'imap';
        $encryptions = $this->hostGuard->allowPrivateHosts() ? ['ssl', 'starttls', 'none'] : ['ssl', 'starttls'];
        $req = $account ? 'sometimes' : 'required';

        $rules = [
            'name' => [$req, 'string', 'max:120'],
            'email_address' => [$req, 'email:rfc', 'max:254', Rule::unique('email_accounts', 'email_address')->where('provider', $account->provider ?? 'imap')->ignore($account?->id)],
            'from_name' => ['nullable', 'string', 'max:120'],
            'sent_folder' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F]/'],
            'drafts_folder' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F]/'],
            'restrictions' => ['sometimes', 'array'],
            'restrictions.read_only' => ['boolean'],
            'restrictions.disable_sending' => ['boolean'],
            'restrictions.save_to_sent' => ['boolean'],
        ];

        if ($isImap) {
            $rules += [
                'imap_host' => [$req, 'string', 'max:253'],
                'imap_port' => [$req, 'integer', Rule::in($this->hostGuard->imapPorts())],
                'imap_encryption' => [$req, Rule::in($encryptions)],
                'smtp_host' => [$req, 'string', 'max:253'],
                'smtp_port' => [$req, 'integer', Rule::in($this->hostGuard->smtpPorts())],
                'smtp_encryption' => [$req, Rule::in($encryptions)],
                'username' => ['nullable', 'string', 'max:254'],
                'password' => [$account ? 'nullable' : 'required', 'string', 'max:1000'],
                'smtp_username' => ['nullable', 'string', 'max:254'],
                'smtp_password' => ['nullable', 'string', 'max:1000'],
            ];
        }

        $data = $request->validate($rules);

        foreach (['imap_host', 'smtp_host'] as $field) {
            if (isset($data[$field])) {
                try {
                    $this->hostGuard->validateHostname($data[$field]);
                } catch (UnsafeHostException $e) {
                    throw ValidationException::withMessages([$field => $e->getMessage()]);
                }
            }
        }

        return $data;
    }
}
