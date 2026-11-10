<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class DeleteEmailDraft extends McpTool
{
    public function __construct(private readonly AccessGuard $guard) {}

    public function name(): string
    {
        return 'delete_email_draft';
    }

    public function title(): string
    {
        return 'Delete email draft';
    }

    public function description(): string
    {
        return 'Delete a SAYA Nexus draft created by this agent. This never deletes messages from the mailbox.';
    }

    protected function properties(): array
    {
        return ['draft_id' => ['type' => 'string', 'format' => 'uuid']];
    }

    protected function required(): array
    {
        return ['draft_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false);
    }

    public function handle(array $args, Agent $agent): array
    {
        $draft = UpdateEmailDraft::ownDraft($agent, $args['draft_id'] ?? null);
        $this->guard->authorize($agent, $draft->emailAccount->uuid, 'can_draft');
        $id = $draft->uuid;
        $draft->delete();

        return ['deleted' => true, 'draft_id' => $id];
    }
}
