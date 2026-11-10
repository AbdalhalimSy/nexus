<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class EmailDraft extends Model
{
    protected $fillable = ['email_account_id', 'agent_id', 'to', 'cc', 'bcc', 'subject', 'body_text', 'body_html', 'reference', 'attachments'];

    protected function casts(): array
    {
        return [
            'to' => 'array',
            'cc' => 'array',
            'bcc' => 'array',
            'reference' => 'array',
            'attachments' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (EmailDraft $draft) {
            $draft->uuid ??= (string) Str::uuid();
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
}
