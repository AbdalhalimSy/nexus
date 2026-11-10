<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email_address
 * @property ?string $from_name
 * @property string $provider
 * @property string $auth_type
 * @property ?string $imap_host
 * @property ?int $imap_port
 * @property ?string $imap_encryption
 * @property ?string $smtp_host
 * @property ?int $smtp_port
 * @property ?string $smtp_encryption
 * @property ?string $username
 * @property ?array $credentials
 * @property string $status
 * @property ?array $capabilities
 * @property ?array $restrictions
 */
class EmailAccount extends Model
{
    public const PROVIDERS = ['imap', 'gmail', 'microsoft'];

    public const ENCRYPTIONS = ['ssl', 'starttls'];

    protected $guarded = ['id', 'uuid', 'credentials'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'capabilities' => 'array',
            'restrictions' => 'array',
            'imap_port' => 'integer',
            'smtp_port' => 'integer',
            'imap_checked_at' => 'datetime',
            'smtp_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (EmailAccount $account) {
            $account->uuid ??= (string) Str::uuid();
        });
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(AgentAccountPermission::class);
    }

    public function sendRequests(): HasMany
    {
        return $this->hasMany(SendRequest::class);
    }

    public function isUsable(): bool
    {
        return $this->status === 'active' && ! empty($this->credentials);
    }

    public function isReadOnly(): bool
    {
        return (bool) ($this->restrictions['read_only'] ?? false);
    }

    public function sendingDisabled(): bool
    {
        return (bool) ($this->restrictions['disable_sending'] ?? false);
    }

    public function hasCredentials(): bool
    {
        return ! empty($this->credentials);
    }

    public function fromAddress(): array
    {
        return ['email' => $this->email_address, 'name' => $this->from_name ?: null];
    }
}
