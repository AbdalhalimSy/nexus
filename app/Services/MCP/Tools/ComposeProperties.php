<?php

namespace App\Services\MCP\Tools;

trait ComposeProperties
{
    protected function composeProperties(): array
    {
        return [
            'to' => self::recipientsProp('Primary recipients.'),
            'cc' => self::recipientsProp('CC recipients.'),
            'bcc' => self::recipientsProp('BCC recipients.'),
            'subject' => ['type' => 'string', 'maxLength' => 900, 'description' => 'Subject. For replies/forwards, leave empty to auto-prefix Re:/Fwd:.'],
            'body_text' => ['type' => 'string', 'maxLength' => 200000, 'description' => 'Plain-text body (required content).'],
            'body_html' => ['type' => 'string', 'maxLength' => 200000, 'description' => 'Optional HTML alternative body.'],
            'mode' => ['type' => 'string', 'enum' => ['new', 'reply', 'reply_all', 'forward'], 'default' => 'new', 'description' => 'reply/reply_all/forward require source_folder and source_uid; the original is quoted automatically and threading headers are set.'],
            'source_folder' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Folder of the original message for reply/forward.'],
            'source_uid' => ['type' => 'integer', 'minimum' => 1, 'description' => 'UID of the original message for reply/forward.'],
            'include_attachments' => ['type' => 'boolean', 'default' => false, 'description' => 'Forward only: attach the original attachments.'],
        ];
    }

    protected function referenceFromArgs(array $args): ?array
    {
        $mode = $args['mode'] ?? 'new';
        if ($mode === 'new') {
            return null;
        }

        return [
            'mode' => $mode,
            'folder' => (string) ($args['source_folder'] ?? ''),
            'uid' => (int) ($args['source_uid'] ?? 0),
            'include_attachments' => (bool) ($args['include_attachments'] ?? false),
        ];
    }
}
