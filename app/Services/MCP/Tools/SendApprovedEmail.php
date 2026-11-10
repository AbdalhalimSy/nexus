<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Approvals\SendExecutor;
use App\Services\Approvals\SendRequestService;
use App\Services\Approvals\SendWorkflowException;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class SendApprovedEmail extends McpTool
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly SendRequestService $requests,
        private readonly SendExecutor $executor,
    ) {}

    public function name(): string
    {
        return 'send_approved_email';
    }

    public function title(): string
    {
        return 'Send approved email';
    }

    public function description(): string
    {
        return 'Deliver a send request that the owner has already approved. Sends exactly the approved payload, at most once. Fails if the request is not in "approved" status. Safe to call repeatedly: a request already sent or in progress is never sent again.';
    }

    protected function properties(): array
    {
        return ['request_id' => ['type' => 'string', 'format' => 'uuid']];
    }

    protected function required(): array
    {
        return ['request_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true);
    }

    public function handle(array $args, Agent $agent): array
    {
        $request = GetSendRequestStatus::ownRequest($agent, $args['request_id'] ?? null);
        $this->guard->authorize($agent, $request->emailAccount->uuid, 'can_execute_approved_send');

        $this->requests->sweep();
        $request->refresh();

        if ($request->status === 'pending') {
            throw new SendWorkflowException('This request is still awaiting owner approval. Poll get_send_request_status.');
        }

        return $this->requests->present($this->executor->execute($request, 'agent'), forAgent: true);
    }
}
