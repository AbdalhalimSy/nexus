<?php

namespace App\Services\Approvals;

/**
 * Produces a deterministic JSON representation of a send payload so that its
 * hash is stable regardless of key order (MySQL JSON columns reorder keys).
 */
class PayloadCanonicalizer
{
    public function canonicalize(array $payload): string
    {
        return json_encode($this->sort($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function hash(array $payload): string
    {
        return hash('sha256', $this->canonicalize($payload));
    }

    private function sort(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($v) => $this->sort($v), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn ($v) => $this->sort($v), $value);
    }
}
