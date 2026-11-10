<?php

namespace App\Services\Email;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores outbound attachment bytes privately (storage/app/private/outbound) and
 * references them by id + sha256 so approved payloads stay tamper-evident.
 */
class OutboundAttachmentStore
{
    private const DIR = 'outbound';

    private const BLOCKED_EXTENSIONS = ['exe', 'bat', 'cmd', 'com', 'scr', 'pif', 'js', 'jse', 'vbs', 'vbe', 'wsf', 'wsh', 'msi', 'ps1', 'jar', 'hta', 'cpl', 'reg', 'lnk'];

    public function store(string $filename, string $contentType, string $contents): array
    {
        $filename = $this->safeFilename($filename);
        $max = (int) config('nexus.mail.max_attachment_bytes');

        if (strlen($contents) > $max) {
            throw new MailOperationException("Attachment {$filename} exceeds the limit of ".number_format($max).' bytes.');
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
            throw new MailOperationException("Attachments of type .{$extension} are not allowed.");
        }

        $id = (string) Str::uuid();
        Storage::disk('local')->put(self::DIR.'/'.$id, $contents);

        return [
            'id' => $id,
            'filename' => $filename,
            'content_type' => $this->safeContentType($contentType),
            'size' => strlen($contents),
            'sha256' => hash('sha256', $contents),
        ];
    }

    public function read(array $meta): string
    {
        $id = (string) ($meta['id'] ?? '');
        if (! Str::isUuid($id)) {
            throw new MailOperationException('Invalid attachment reference.');
        }

        $path = self::DIR.'/'.$id;
        if (! Storage::disk('local')->exists($path)) {
            throw new MailOperationException('Attachment file is missing.');
        }

        $contents = Storage::disk('local')->get($path);
        if (! hash_equals((string) ($meta['sha256'] ?? ''), hash('sha256', $contents))) {
            throw new MailOperationException('Attachment integrity check failed.');
        }

        return $contents;
    }

    public function delete(array $meta): void
    {
        $id = (string) ($meta['id'] ?? '');
        if (Str::isUuid($id)) {
            Storage::disk('local')->delete(self::DIR.'/'.$id);
        }
    }

    public function safeFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"<>:|?*\/\\\\]/u', '_', $name) ?? 'attachment';
        $name = trim($name, ". \t");

        return mb_substr($name !== '' ? $name : 'attachment', 0, 180);
    }

    private function safeContentType(string $type): string
    {
        $type = strtolower(trim($type));

        return preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $type) ? $type : 'application/octet-stream';
    }
}
