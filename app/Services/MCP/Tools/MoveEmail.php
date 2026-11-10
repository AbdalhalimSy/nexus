<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class MoveEmail extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'move_email';
    }

    public function title(): string
    {
        return 'Move email';
    }

    public function description(): string
    {
        return 'Move a message to another existing folder using IMAP MOVE (servers without MOVE are refused rather than using delete+expunge). Never deletes permanently.';
    }

    protected function properties(): array
    {
        return [
            'account_id' => self::accountIdProp(),
            'folder' => self::folderProp(),
            'uid' => self::uidProp(),
            'destination_folder' => ['type' => 'string', 'maxLength' => 200],
        ];
    }

    protected function required(): array
    {
        return ['account_id', 'uid', 'destination_folder'];
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(title: $this->title(), readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false);
    }

    public function handle(array $args, Agent $agent): array
    {
        $folder = MailReader::validateFolder((string) ($args['folder'] ?? 'INBOX'));
        $destination = MailReader::validateFolder((string) $args['destination_folder']);
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_move', $folder);
        $this->guard->authorize($agent, $account->uuid, 'can_move', $destination);

        if (strcasecmp($folder, $destination) === 0) {
            return ['moved' => false, 'reason' => 'Source and destination are the same folder.'];
        }

        $newUid = $this->reader->move($account, $folder, (int) $args['uid'], $destination);

        return ['moved' => true, 'account_id' => $account->uuid, 'from_folder' => $folder, 'to_folder' => $destination, 'new_uid' => $newUid];
    }
}
