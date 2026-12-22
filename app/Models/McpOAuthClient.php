<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cliente OAuth 2.1 registrado dinamicamente (RFC 7591) para acesso ao MCP.
 *
 * @property int $id
 * @property string $client_id
 * @property string|null $client_secret_hash
 * @property string $name
 * @property list<string> $redirect_uris
 * @property string $token_endpoint_auth_method
 */
class McpOAuthClient extends Model
{
    protected $table = 'mcp_oauth_clients';

    protected $fillable = [
        'client_id',
        'client_secret_hash',
        'name',
        'redirect_uris',
        'token_endpoint_auth_method',
    ];

    protected $hidden = [
        'client_secret_hash',
    ];

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
        ];
    }

    public function hasRedirectUri(string $uri): bool
    {
        return in_array($uri, $this->redirect_uris ?? [], true);
    }

    public function verifySecret(?string $secret): bool
    {
        if ($this->token_endpoint_auth_method === 'none') {
            return true;
        }

        if ($secret === null || $secret === '' || $this->client_secret_hash === null) {
            return false;
        }

        return hash_equals($this->client_secret_hash, hash('sha256', $secret));
    }
}
