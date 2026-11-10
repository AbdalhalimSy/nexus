<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentAccountPermission extends Model
{
    public const ABILITIES = [
        'can_read',
        'can_search',
        'can_read_attachments',
        'can_draft',
        'can_request_send',
        'can_execute_approved_send',
        'can_mark',
        'can_move',
    ];

    protected $fillable = [...self::ABILITIES, 'agent_id', 'email_account_id', 'allowed_folders'];

    protected function casts(): array
    {
        return array_fill_keys(self::ABILITIES, 'boolean') + ['allowed_folders' => 'array'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }

    public function allowsFolder(string $folder): bool
    {
        $allowed = $this->allowed_folders;

        if ($allowed === null || $allowed === []) {
            return true;
        }

        foreach ($allowed as $entry) {
            if (strcasecmp((string) $entry, $folder) === 0) {
                return true;
            }
        }

        return false;
    }
}
