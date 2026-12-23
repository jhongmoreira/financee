<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Código temporário de autorização OAuth 2.1 (PKCE S256), uso único.
 *
 * @property int $id
 * @property string $code_hash
 * @property string $client_id
 * @property int $user_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string $code_challenge_method
 * @property string|null $resource
 * @property list<string> $scopes
 * @property int|null $max_history_months
 * @property int|null $max_write_amount_cents
 * @property int|null $max_writes_per_day
 * @property bool $hide_notes
 * @property string|null $instructions
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property-read User|null $user
 */
class McpOAuthCode extends Model
{
    protected $table = 'mcp_oauth_codes';

    protected $fillable = [
        'code_hash',
        'client_id',
        'user_id',
        'redirect_uri',
        'code_challenge',
        'code_challenge_method',
        'resource',
        'scopes',
        'max_history_months',
        'max_write_amount_cents',
        'max_writes_per_day',
        'hide_notes',
        'instructions',
        'expires_at',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'max_history_months' => 'integer',
            'max_write_amount_cents' => 'integer',
            'max_writes_per_day' => 'integer',
            'hide_notes' => 'boolean',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
