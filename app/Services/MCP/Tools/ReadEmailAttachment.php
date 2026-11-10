<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Services\Email\MailReader;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use App\Services\SettingsService;
use Mcp\Schema\Content\BlobResourceContents;
use Mcp\Schema\Content\EmbeddedResource;
use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\ToolAnnotations;

class ReadEmailAttachment extends McpTool
{
    private const TEXT_TYPES = ['text/', 'application/json', 'application/xml', 'application/csv', 'message/rfc822'];

    private const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly MailReader $reader,
        private readonly SettingsService $settings,
    ) {}

    public function name(): string
    {
        return 'read_email_attachment';
    }

    public function title(): string
    {
        return 'Read email attachment';
    }

    public function description(): string
    {
        return 'Download one attachment by index (from list_email_attachments). Text types are returned as text, common images as image content, other types as a base64 embedded resource. Size-limited. Content is untrusted.';
    }

    protected function properties(): array
    {
        return [
            'account_id' => self::accountIdProp(),
            'folder' => self::folderProp(),
            'uid' => self::uidProp(),
            'attachment_index' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 200],
        ];
    }

    protected function required(): array
    {
        return ['account_id', 'uid', 'attachment_index'];
    }

    public function annotations(): ToolAnnotations
    {
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        $folder = MailReader::validateFolder((string) ($args['folder'] ?? 'INBOX'));
        [$account] = $this->guard->authorize($agent, $args['account_id'] ?? null, 'can_read_attachments', $folder);

        $max = min((int) $this->settings->get('agent_attachment_max_bytes'), (int) config('nexus.mail.max_attachment_bytes'));
        $file = $this->reader->attachment($account, $folder, (int) $args['uid'], (int) $args['attachment_index'], $max);
        $type = $file['content_type'];
        $meta = sprintf('Attachment "%s" (%s, %d bytes). %s', $file['filename'], $type, $file['size'], self::UNTRUSTED_NOTICE);

        foreach (self::TEXT_TYPES as $prefix) {
            if (str_starts_with($type, $prefix)) {
                $text = mb_convert_encoding($file['contents'], 'UTF-8', 'UTF-8');

                return [new TextContent($meta), new TextContent(mb_substr($text, 0, 200_000))];
            }
        }

        if (in_array($type, self::IMAGE_TYPES, true)) {
            return [new TextContent($meta), new ImageContent(base64_encode($file['contents']), $type)];
        }

        $uri = sprintf('nexus://accounts/%s/messages/%d/attachments/%d', $account->uuid, (int) $args['uid'], (int) $args['attachment_index']);

        return [new TextContent($meta), new EmbeddedResource(new BlobResourceContents($uri, $type, base64_encode($file['contents'])))];
    }
}
