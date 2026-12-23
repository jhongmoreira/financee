<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de auditoria das ações de escrita executadas via MCP.
 * Usado para rastreabilidade e para aplicar a cota diária de escritas por token.
 *
 * @property int $id
 * @property int $mcp_token_id
 * @property int $user_id
 * @property string $tool
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property int|null $amount_cents
 * @property string $summary
 * @property CarbonImmutable $created_at
 */
class McpWriteLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'mcp_token_id',
        'user_id',
        'tool',
        'subject_type',
        'subject_id',
        'amount_cents',
        'summary',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<McpToken, $this> */
    public function token(): BelongsTo
    {
        return $this->belongsTo(McpToken::class, 'mcp_token_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
