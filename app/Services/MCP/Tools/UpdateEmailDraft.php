<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Models\EmailDraft;
use App\Services\Email\DraftService;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class UpdateEmailDraft extends McpTool
{
    use ComposeProperties;

    public function __construct(private readonly AccessGuard $guard, private readonly DraftService $drafts) {}

    public function name(): string
    {
        return 'update_email_draft';
    }

    public function title(): string
    {
        return 'Update email draft';
    }

    public function description(): string
    {
        return 'Update fields of a draft previously created by this agent. Only provided fields change.';
    }

    protected function properties(): array
    {
        $props = $this->composeProperties();
        unset($props['mode'], $props['source_folder'], $props['source_uid'], $props['include_attachments']);

        return ['draft_id' => ['type' => 'string', 'format' => 'uuid']] + $props;
    }

    protected function required(): array
    {
        return ['draft_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false);
    }

    public function handle(array $args, Agent $agent): array
    {
        $draft = self::ownDraft($agent, $args['draft_id'] ?? null);
        $this->guard->authorize($agent, $draft->emailAccount->uuid, 'can_draft');

        $input = array_intersect_key($args, array_flip(['to', 'cc', 'bcc', 'subject', 'body_text', 'body_html']));
        $draft = $this->drafts->update($draft, $input);

        return ['updated' => true] + $this->drafts->present($draft->load('emailAccount', 'agent'));
    }

    public static function ownDraft(Agent $agent, mixed $id): EmailDraft
    {
        return EmailDraft::query()
            ->where('uuid', is_string($id) ? $id : '')
            ->where('agent_id', $agent->id)
            ->with('emailAccount')
            ->firstOrFail();
    }
}
