<?php

namespace App\Services\Email;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Builds the exact MIME message for an approved, immutable send payload.
 */
class MessageComposer
{
    public function __construct(private readonly OutboundAttachmentStore $attachments) {}

    public function compose(array $payload): Email
    {
        $email = (new Email)
            ->from($this->address($payload['from']))
            ->subject((string) $payload['subject'])
            ->text((string) ($payload['text'] ?? ''), 'utf-8');

        if (! empty($payload['html'])) {
            $email->html((string) $payload['html'], 'utf-8');
        }

        foreach (['to' => 'to', 'cc' => 'cc', 'bcc' => 'bcc'] as $key => $method) {
            $list = array_map(fn ($a) => $this->address($a), $payload[$key] ?? []);
            if ($list !== []) {
                $email->{$method}(...$list);
            }
        }

        if (! empty($payload['reply_to'])) {
            $email->replyTo($this->address($payload['reply_to']));
        }

        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', trim((string) $payload['message_id'], '<>'));
        if (! empty($payload['in_reply_to'])) {
            $headers->addIdHeader('In-Reply-To', $this->ids($payload['in_reply_to']));
        }
        if (! empty($payload['references'])) {
            $headers->addIdHeader('References', $this->ids($payload['references']));
        }
        $headers->addTextHeader('X-Mailer', 'SAYA Nexus');

        foreach ($payload['attachments'] ?? [] as $meta) {
            $email->attach($this->attachments->read($meta), $meta['filename'], $meta['content_type']);
        }

        return $email;
    }

    private function address(array $a): Address
    {
        return new Address((string) $a['email'], (string) ($a['name'] ?? ''));
    }

    /** @return list<string> */
    private function ids(string $value): array
    {
        preg_match_all('/<([^<>\s]{1,250})>/', $value, $m);

        return array_slice($m[1] ?: [trim($value, '<> ')], -20);
    }
}
