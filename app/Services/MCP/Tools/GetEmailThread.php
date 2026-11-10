<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class GetEmailThread extends McpTool
{
    public function __construct(private readonly AccessGuard $guard, private readonly MailReader $reader) {}

    public function name(): string
    {
        return 'get_email_thread';
    }

    public function title(): string
    {
        return 'Get email thread';
    }

    public function description(): string
    {
        return 'Return summaries of messages in the same conversation as the given message, reconstructed from Message-ID / In-Reply-To / References headers within the folder (max 25). Use read_email for bodies.';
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

        return ['account_id' => $account->uuid, 'security_notice' => self::UNTRUSTED_NOTICE] + $this->reader->thread($account, $folder, (int) $args['uid']);
    }
}
