<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class MarkEmail extends McpTool
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly MailReader $reader,
        private readonly bool $seen,
    ) {}

    public function name(): string
    {
        return $this->seen ? 'mark_email_read' : 'mark_email_unread';
    }

    public function title(): string
    {
        return $this->seen ? 'Mark email as read' : 'Mark email as unread';
    }

    public function description(): string
    {
        return $this->seen ? 'Set the \\Seen flag on a message.' : 'Remove the \\Seen flag from a message.';
    }

    protected function properties(): array
    {
        return ['account_id' => self::accountIdProp(), 'folder' => self::folderProp(), 'uid' => self::uidProp()];
    }

    protected function required(): array
    {
        return ['account_id', 'uid'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false);
    }

    public function handle(array $args, Agent $agent): array
    {
        $folder = MailReader::validateFolder((string) ($args['folder'] ?? 'INBOX'));
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_mark', $folder);
        $this->reader->setSeen($account, $folder, (int) $args['uid'], $this->seen);

        return ['account_id' => $account->uuid, 'folder' => $folder, 'uid' => (int) $args['uid'], 'seen' => $this->seen];
    }
}
