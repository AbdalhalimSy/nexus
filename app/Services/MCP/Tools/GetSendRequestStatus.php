<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Models\SendRequest;
use App\Services\Approvals\SendRequestService;
use App\Services\MCP\McpTool;
use Mcp\Schema\ToolAnnotations;

class GetSendRequestStatus extends McpTool
{
    public function __construct(private readonly SendRequestService $requests) {}

    public function name(): string
    {
        return 'get_send_request_status';
    }

    public function title(): string
    {
        return 'Get send request status';
    }

    public function description(): string
    {
        return 'Get the approval and delivery status of a send request created by this agent (pending, approved, rejected, expired, cancelled, sending, sent, failed, uncertain).';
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
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        $this->requests->sweep();

        return $this->requests->present(self::ownRequest($agent, $args['request_id'] ?? null), forAgent: true);
    }

    public static function ownRequest(Agent $agent, mixed $id): SendRequest
    {
        return SendRequest::query()
            ->where('uuid', is_string($id) ? $id : '')
            ->where('agent_id', $agent->id)
            ->with('emailAccount')
            ->firstOrFail();
    }
}
