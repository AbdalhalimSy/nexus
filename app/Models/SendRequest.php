<?php

namespace App\Models;

use App\Services\Approvals\ImmutablePayloadException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property string $status
 * @property array $payload
 * @property string $payload_hash
 * @property ?string $approved_payload_hash
 * @property string $message_id
 */
class SendRequest extends Model
{
    public const IMMUTABLE = ['payload', 'payload_hash', 'message_id', 'email_account_id', 'agent_id', 'source', 'idempotency_key', 'idempotency_scope'];

    public const OPEN_STATUSES = ['pending', 'approved'];

    public const FINAL_STATUSES = ['rejected', 'cancelled', 'expired', 'sent', 'failed', 'uncertain'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'expires_at' => 'datetime',
            'sending_started_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (SendRequest $request) {
            $request->uuid ??= (string) Str::uuid();
        });

        static::updating(function (SendRequest $request) {
            foreach (self::IMMUTABLE as $field) {
                if ($request->isDirty($field)) {
                    throw new ImmutablePayloadException("Send request field [{$field}] is immutable.");
                }
            }
        });
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(SendAttempt::class)->orderBy('attempt_number');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
