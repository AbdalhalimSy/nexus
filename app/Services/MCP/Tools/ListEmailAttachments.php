<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class ListEmailAttachments extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'list_email_attachments';
    }

    public function title(): string
    {
        return 'List email attachments';
    }

    public function description(): string
    {
        return 'List attachment metadata (index, filename, content type, encoded size) for a message.';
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
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        $folder = MailReader::validateFolder((string) ($args['folder'] ?? 'INBOX'));
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_read', $folder);

        return [
            'account_id' => $account->uuid,
            'folder' => $folder,
            'uid' => (int) $args['uid'],
            'attachments' => $this->reader->attachments($account, $folder, (int) $args['uid']),
        ];
    }
}
