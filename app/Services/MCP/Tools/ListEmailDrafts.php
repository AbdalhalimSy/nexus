<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Models\EmailDraft;
use App\Services\Email\DraftService;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class ListEmailDrafts extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly DraftService $drafts) {}

    public function name(): string
    {
        return 'list_email_drafts';
    }

    public function title(): string
    {
        return 'List email drafts';
    }

    public function description(): string
    {
        return 'List drafts created by this agent, optionally filtered to one account.';
    }

    protected function properties(): array
    {
        return [
            'account_id' => self::accountIdProp(),
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        if (! empty($args['account_id'])) {
            [$account] = $this->guard->authorize($agent, $args['account_id'], 'can_draft');
            $accountIds = [$account->id];
        } else {
            $accountIds = $this->guard->permittedAccounts($agent, 'can_draft')->pluck('email_account_id')->all();
        }

        $page = $this->drafts->list($accountIds, $agent->id, (int) ($args['page'] ?? 1), (int) ($args['per_page'] ?? 20));

        return [
            'page' => $page->currentPage(),
            'total' => $page->total(),
            'drafts' => collect($page->items())->map(fn (EmailDraft $d) => $this->drafts->present($d))->all(),
        ];
    }
}
