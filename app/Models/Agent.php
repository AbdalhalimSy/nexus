<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $status
 */
class Agent extends Model
{
    protected $fillable = ['name', 'description', 'client_type'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Agent $agent) {
            $agent->uuid ??= (string) Str::uuid();
        });
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(AgentToken::class);
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(AgentAccountPermission::class);
    }

    public function sendRequests(): HasMany
    {
        return $this->hasMany(SendRequest::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
