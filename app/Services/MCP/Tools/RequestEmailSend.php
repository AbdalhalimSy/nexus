<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Approvals\SendRequestService;
use App\Services\Email\ComposeService;
use App\Services\Email\DraftService;
use App\Services\Email\MailOperationException;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class RequestEmailSend extends McpTool
{
    use ComposeProperties;

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly ComposeService $compose,
        private readonly DraftService $drafts,
        private readonly SendRequestService $requests,
    ) {}

    public function name(): string
    {
        return 'request_email_send';
    }

    public function title(): string
    {
        return 'Request email send (owner approval)';
    }

    public function description(): string
    {
        return 'Submit an outgoing email for owner approval. Nothing is sent until the owner approves the exact message in the dashboard. Returns a request_id immediately; poll get_send_request_status. Provide either draft_id or message fields. Use a unique idempotency_key per intended email so retries never create duplicates.';
    }

    protected function properties(): array
    {
        return ['account_id' => self::accountIdProp()]
            + $this->composeProperties()
            + [
                'draft_id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'Send an existing draft created by this agent instead of inline fields.'],
                'idempotency_key' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 120, 'pattern' => '^[A-Za-z0-9._:-]+$'],
            ];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false);
    }

    public function handle(array $args, Agent $agent): array
    {
        $draft = null;
        if (! empty($args['draft_id'])) {
            $draft = UpdateEmailDraft::ownDraft($agent, $args['draft_id']);
            if ($draft->emailAccount->uuid !== ($args['account_id'] ?? null)) {
                throw new MailOperationException('The draft belongs to a different account.');
            }
            [$input, $reference] = $this->drafts->toComposeInput($draft);
        } else {
            $input = $args;
            $reference = $this->referenceFromArgs($args);
        }

        $folder = $reference ? MailReader::validateFolder((string) $reference['folder']) : null;
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_request_send', $folder);
        if ($folder !== null) {
            $this->guard->authorize($agent, $account->uuid, 'can_read', $folder);
        }
        if (($reference['mode'] ?? null) === 'forward' && ! empty($reference['include_attachments'])) {
            $this->guard->authorize($agent, $account->uuid, 'can_read_attachments', $folder);
        }

        if (trim((string) ($input['body_text'] ?? '')) === '' && trim((string) ($input['body_html'] ?? '')) === '' && ($reference['mode'] ?? 'new') === 'new') {
            throw new MailOperationException('A message body is required.');
        }

        $payload = $this->compose->buildPayload($account, $input, $reference);
        $result = $this->requests->requestFromAgent($agent, $account, $payload, $args['idempotency_key'] ?? null, $draft);

        return [
            'replayed' => $result['replayed'],
            'recipients' => [
                'to' => array_column($payload['to'], 'email'),
                'cc' => array_column($payload['cc'], 'email'),
                'bcc' => array_column($payload['bcc'], 'email'),
            ],
            'subject' => $payload['subject'],
            'attachments' => count($payload['attachments']),
        ] + $this->requests->present($result['request'], forAgent: true);
    }
}
