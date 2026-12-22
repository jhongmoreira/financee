<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Token de acesso ao servidor MCP (somente leitura) configurável por usuário.
 * O token puro nunca é salvo no banco — apenas o hash SHA-256 e um prefixo.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $token_hash
 * @property string $token_prefix
 * @property list<string> $scopes
 * @property int|null $max_history_months
 * @property bool $hide_notes
 * @property string|null $instructions
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $revoked_at
 * @property-read User|null $user
 */
class McpToken extends Model
{
    use BelongsToUser;

    /** @var array<string, array{label: string, description: string}> */
    public const SCOPES = [
        'summary' => [
            'label' => 'Resumo do mês',
            'description' => 'Receitas, despesas, saldo geral e previsto.',
        ],
        'accounts' => [
            'label' => 'Contas e saldos',
            'description' => 'Bancos, carteira e saldos atuais.',
        ],
        'transactions' => [
            'label' => 'Lançamentos e categorias',
            'description' => 'Extrato, buscas e categorias.',
        ],
        'cards' => [
            'label' => 'Cartões e faturas',
            'description' => 'Limites, faturas e compras no cartão.',
        ],
        'budgets' => [
            'label' => 'Orçamentos',
            'description' => 'Metas mensais por categoria e progresso.',
        ],
        'forecast' => [
            'label' => 'Previsão de saldo',
            'description' => 'Projeção dos próximos meses.',
        ],
        'investments' => [
            'label' => 'Investimentos',
            'description' => 'Carteiras, ativos e rentabilidade.',
        ],
        'reports' => [
            'label' => 'Relatórios',
            'description' => 'Gastos por categoria e evolução mensal.',
        ],
        'recurrences' => [
            'label' => 'Lançamentos fixos',
            'description' => 'Salário, aluguel e assinaturas.',
        ],
    ];

    /** @var array<int|string, string> */
    public const HISTORY_OPTIONS = [
        '' => 'Todo o histórico',
        '3' => 'Últimos 3 meses',
        '6' => 'Últimos 6 meses',
        '12' => 'Último ano',
        '24' => 'Últimos 2 anos',
    ];

    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'token_prefix',
        'scopes',
        'max_history_months',
        'hide_notes',
        'instructions',
        'last_used_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'max_history_months' => 'integer',
            'hide_notes' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Gera um novo token puro (exibido apenas uma vez) e persiste apenas seu hash SHA-256.
     *
     * @param  array{name: string, scopes: list<string>, max_history_months?: int|null, hide_notes?: bool, instructions?: string|null}  $attributes
     * @return array{token: self, plain: string}
     */
    public static function generate(User $user, array $attributes): array
    {
        $plain = 'fn_mcp_'.Str::random(40);

        /** @var self $token */
        $token = self::query()->create([
            'user_id' => $user->id,
            'name' => $attributes['name'],
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 14),
            'scopes' => array_values(array_intersect($attributes['scopes'], array_keys(self::SCOPES))),
            'max_history_months' => $attributes['max_history_months'] ?? null,
            'hide_notes' => (bool) ($attributes['hide_notes'] ?? false),
            'instructions' => isset($attributes['instructions']) && trim($attributes['instructions']) !== ''
                ? trim($attributes['instructions'])
                : null,
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function minDate(): ?CarbonImmutable
    {
        if (! $this->max_history_months) {
            return null;
        }

        return CarbonImmutable::today()->subMonthsNoOverflow($this->max_history_months)->startOfMonth();
    }

    /** @param Builder<McpToken> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }
}
