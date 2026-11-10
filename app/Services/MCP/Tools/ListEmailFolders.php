<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class ListEmailFolders extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'list_email_folders';
    }

    public function title(): string
    {
        return 'List email folders';
    }

    public function description(): string
    {
        return 'List IMAP folders for an authorized account (filtered to folders this agent may access). Includes special-use hints (inbox, sent, drafts, trash, junk, archive).';
    }

    protected function properties(): array
    {
        return ['account_id' => self::accountIdProp()];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        [$account, $permission] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_read');

        $folders = array_values(array_filter($this->reader->folders($account), fn ($f) => $permission->allowsFolder($f['path'])));

        return ['account_id' => $account->uuid, 'folders' => $folders];
    }
}
