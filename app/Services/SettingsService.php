<?php

namespace App\Services;

use App\Models\Setting;

class SettingsService
{
    public const DEFAULTS = [
        'mcp_enabled' => true,
        'mcp_oauth_enabled' => false,
        'approval_expire_hours' => 72,
        'agent_attachment_max_bytes' => 5 * 1024 * 1024,
        'block_remote_images' => true,
        'token_default_expiry_days' => 90,
        'audit_retention_days' => 180,
    ];

    private ?array $cache = null;

    public function all(): array
    {
        if ($this->cache === null) {
            $stored = Setting::query()->pluck('value', 'key')->all();
            $this->cache = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        }

        return $this->cache;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function update(array $values): array
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
        $this->cache = null;

        return $this->all();
    }
}
