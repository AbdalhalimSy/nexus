<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use DirectoryTree\ImapEngine\Mailbox;
use Mcp\Schema\ToolAnnotations;

class GetAccountStatus extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'get_account_status';
    }

    public function title(): string
    {
        return 'Get account status';
    }

    public function description(): string
    {
        return 'Check live IMAP connectivity for an authorized account and return INBOX message/unread counts.';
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
        return new ToolAnnotations(title: $this->title(), readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: true);
    }

    public function handle(array $args, Agent $agent): array
    {
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_read');

        $status = $this->reader->withMailbox($account, fn (Mailbox $m) => $m->inbox()->status());

        return [
            'account_id' => $account->uuid,
            'connected' => true,
            'inbox_messages' => (int) ($status['MESSAGES'] ?? 0),
            'inbox_unread' => (int) ($status['UNSEEN'] ?? 0),
            'checked_at' => now()->toIso8601String(),
        ];
    }
}
