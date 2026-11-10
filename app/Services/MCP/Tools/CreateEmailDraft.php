<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\DraftService;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class CreateEmailDraft extends McpTool
{
    use ComposeProperties;

    public function __construct(private readonly AccessGuard $guard, private readonly DraftService $drafts) {}

    public function name(): string
    {
        return 'create_email_draft';
    }

    public function title(): string
    {
        return 'Create email draft';
    }

    public function description(): string
    {
        return 'Save a draft in SAYA Nexus for an authorized account (visible to the owner in the dashboard). Drafts are never sent automatically; use request_email_send with draft_id to ask for approval.';
    }

    protected function properties(): array
    {
        return ['account_id' => self::accountIdProp()] + $this->composeProperties();
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false);
    }

    public function handle(array $args, Agent $agent): array
    {
        $reference = $this->referenceFromArgs($args);
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_draft', $reference ? MailReader::validateFolder($reference['folder']) : null);

        $draft = $this->drafts->create($account, $args + ['reference' => $reference], $agent);

        return ['created' => true] + $this->drafts->present($draft->load('emailAccount', 'agent'));
    }
}
