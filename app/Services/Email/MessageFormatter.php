<?php

namespace App\Services\Email;

use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\BodyStructurePart;
use DirectoryTree\ImapEngine\MessageInterface;
use Illuminate\Support\Str;
use Throwable;

class MessageFormatter
{
    public function address(?Address $address): ?array
    {
        if (! $address) {
            return null;
        }

        return ['email' => $address->email(), 'name' => $address->name() ?: null];
    }

    /** @param  Address[]  $addresses */
    public function addresses(array $addresses): array
    {
        return array_values(array_filter(array_map(fn ($a) => $this->address($a), $addresses)));
    }

    public function summary(MessageInterface $message, string $folder): array
    {
        $flags = array_map('strtolower', $message->flags());
        $structure = null;
        try {
            $structure = $message->bodyStructure();
        } catch (Throwable) {
            // Body structure is optional for summaries.
        }

        return [
            'uid' => $message->uid(),
            'folder' => $folder,
            'message_id' => $this->safe(fn () => $message->messageId()),
            'subject' => $this->clean($this->safe(fn () => $message->subject()) ?? ''),
            'from' => $this->safe(fn () => $this->address($message->from())),
            'to' => $this->safe(fn () => $this->addresses($message->to())) ?? [],
            'date' => $this->safe(fn () => $message->date()?->toIso8601String()),
            'seen' => in_array('\\seen', $flags, true),
            'flagged' => in_array('\\flagged', $flags, true),
            'answered' => in_array('\\answered', $flags, true),
            'draft' => in_array('\\draft', $flags, true),
            'size' => $message->size(),
            'has_attachments' => $structure ? $structure->hasAttachments() : null,
        ];
    }

    /**
     * @return array<int, array{index: int, part: string, filename: string, content_type: string, size: ?int, inline: bool}>
     */
    public function attachmentParts(MessageInterface $message): array
    {
        $structure = $message->bodyStructure();
        if (! $structure) {
            return [];
        }

        $result = [];
        foreach ($structure->attachments() as $index => $part) {
            /** @var BodyStructurePart $part */
            $result[] = [
                'index' => $index,
                'part' => $part->partNumber(),
                'filename' => $this->clean($part->filename() ?: 'attachment-'.($index + 1)),
                'content_type' => strtolower($part->contentType()),
                'size' => $part->size(),
                'inline' => $part->isInline(),
            ];
        }

        return $result;
    }

    public function clean(string $value): string
    {
        // Remove control characters (except tab/newline) that could confuse terminals or log viewers.
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    }

    public function truncate(?string $text, int $limit): array
    {
        $text = $text ?? '';
        $length = mb_strlen($text);

        return [
            'text' => $length > $limit ? mb_substr($text, 0, $limit) : $text,
            'truncated' => $length > $limit,
            'length' => $length,
        ];
    }

    public function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)[^>]*>.*?</\1>#si', '', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>|</p>|</div>|</tr>|</h[1-6]>|</li>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    private function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return null;
        }
    }

    public function headerValue(MessageInterface $message, string $name): ?string
    {
        try {
            $value = $message->header($name)?->getRawValue();

            return $value === null ? null : Str::limit((string) $value, 4000, '');
        } catch (Throwable) {
            return null;
        }
    }
}
