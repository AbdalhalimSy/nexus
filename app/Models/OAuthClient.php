<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An MCP client registered through OAuth dynamic client registration.
 *
 * @property string $client_id
 * @property string $name
 * @property list<string> $redirect_uris
 */
class OAuthClient extends Model
{
    protected $table = 'oauth_clients';

    protected $fillable = ['client_id', 'name', 'redirect_uris', 'client_uri', 'registration_ip'];

    protected function casts(): array
    {
        return ['redirect_uris' => 'array', 'last_used_at' => 'datetime'];
    }
}
