<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class ListEmails extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'list_emails';
    }

    public function title(): string
    {
        return 'List emails';
    }

    public function description(): string
    {
        return 'List message summaries (newest first) in a folder of an authorized account. Paginated; does not mark messages as read.';
    }

    protected function properties(): array
    {
        return [
            'account_id' => self::accountIdProp(),
            'folder' => self::folderProp(),
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
            'unread_only' => ['type' => 'boolean', 'default' => false],
        ];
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
        $folder = MailReader::validateFolder((string) ($args['folder'] ?? 'INBOX'));
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_read', $folder);

        $result = $this->reader->listMessages($account, $folder, (int) ($args['page'] ?? 1), (int) ($args['per_page'] ?? 20), [
            'unseen' => (bool) ($args['unread_only'] ?? false),
        ]);

        return ['account_id' => $account->uuid, 'security_notice' => self::UNTRUSTED_NOTICE] + $result;
    }
}
