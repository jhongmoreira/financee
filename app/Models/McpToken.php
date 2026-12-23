<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Token de acesso ao servidor MCP configurável por usuário.
 * Por padrão os tokens têm acesso apenas aos escopos de leitura; escrita exige opt-in explícito.
 * O token puro nunca é salvo no banco — apenas o hash SHA-256 e um prefixo.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $token_hash
 * @property string $token_prefix
 * @property string|null $oauth_client_id
 * @property string|null $refresh_token_hash
 * @property list<string> $scopes
 * @property int|null $max_history_months
 * @property int|null $max_write_amount_cents
 * @property int|null $max_writes_per_day
 * @property bool $hide_notes
 * @property string|null $instructions
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property-read User|null $user
 */
class McpToken extends Model
{
    use BelongsToUser;

    public const DEFAULT_MAX_WRITE_AMOUNT_CENTS = 500_000; // R$ 5.000,00

    public const HARD_MAX_WRITE_AMOUNT_CENTS = 10_000_000; // R$ 100.000,00

    public const DEFAULT_MAX_WRITES_PER_DAY = 20;

    public const HARD_MAX_WRITES_PER_DAY = 100;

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

    /**
     * Escopos de escrita (opt-in explícito; nunca concedidos a tokens antigos).
     * Não inclui exclusão definitiva de registros, contas ou cartões.
     *
     * @var array<string, array{label: string, description: string}>
     */
    public const WRITE_SCOPES = [
        'transactions:write' => [
            'label' => 'Criar e editar lançamentos',
            'description' => 'Adiciona despesas/receitas em conta ou cartão, transfere entre contas, ajusta o saldo de contas e marca como pago/pendente (sem excluir).',
        ],
        'categories:write' => [
            'label' => 'Criar categorias',
            'description' => 'Cria categorias e subcategorias de receitas ou despesas.',
        ],
        'budgets:write' => [
            'label' => 'Definir orçamentos',
            'description' => 'Cria ou ajusta limites mensais (ou padrão) por categoria de despesa.',
        ],
        'recurrences:write' => [
            'label' => 'Criar lançamentos fixos',
            'description' => 'Cadastra novas despesas ou receitas recorrentes.',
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

    /** @var array<int|string, string> */
    public const WRITE_AMOUNT_OPTIONS = [
        '50000' => 'Até R$ 500,00 por operação',
        '100000' => 'Até R$ 1.000,00 por operação',
        '500000' => 'Até R$ 5.000,00 por operação (padrão)',
        '1000000' => 'Até R$ 10.000,00 por operação',
        '5000000' => 'Até R$ 50.000,00 por operação',
        '10000000' => 'Até R$ 100.000,00 por operação (máximo)',
    ];

    /** @var array<int|string, string> */
    public const WRITE_DAILY_OPTIONS = [
        '5' => '5 operações por dia',
        '10' => '10 operações por dia',
        '20' => '20 operações por dia (padrão)',
        '50' => '50 operações por dia',
        '100' => '100 operações por dia (máximo)',
    ];

    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'token_prefix',
        'oauth_client_id',
        'refresh_token_hash',
        'scopes',
        'max_history_months',
        'max_write_amount_cents',
        'max_writes_per_day',
        'hide_notes',
        'instructions',
        'last_used_at',
        'expires_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
        'refresh_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'max_history_months' => 'integer',
            'max_write_amount_cents' => 'integer',
            'max_writes_per_day' => 'integer',
            'hide_notes' => 'boolean',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public static function allScopeKeys(): array
    {
        return array_merge(array_keys(self::SCOPES), array_keys(self::WRITE_SCOPES));
    }

    /**
     * Gera um novo token puro (exibido apenas uma vez) e persiste apenas seu hash SHA-256.
     *
     * @param  array{name: string, scopes: list<string>, max_history_months?: int|null, max_write_amount_cents?: int|null, max_writes_per_day?: int|null, hide_notes?: bool, instructions?: string|null}  $attributes
     * @return array{token: self, plain: string}
     */
    public static function generate(User $user, array $attributes): array
    {
        $plain = 'fn_mcp_'.Str::random(40);
        $scopes = array_values(array_intersect($attributes['scopes'], self::allScopeKeys()));
        $hasWrite = array_intersect($scopes, array_keys(self::WRITE_SCOPES)) !== [];

        /** @var self $token */
        $token = self::query()->create([
            'user_id' => $user->id,
            'name' => $attributes['name'],
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 14),
            'scopes' => $scopes,
            'max_history_months' => $attributes['max_history_months'] ?? null,
            'max_write_amount_cents' => $hasWrite
                ? self::clampWriteAmount($attributes['max_write_amount_cents'] ?? null)
                : null,
            'max_writes_per_day' => $hasWrite
                ? self::clampWritesPerDay($attributes['max_writes_per_day'] ?? null)
                : null,
            'hide_notes' => (bool) ($attributes['hide_notes'] ?? false),
            'instructions' => isset($attributes['instructions']) && trim($attributes['instructions']) !== ''
                ? trim($attributes['instructions'])
                : null,
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    /**
     * Gera um par access_token + refresh_token vinculado a um cliente OAuth 2.1.
     *
     * @param  array{name: string, scopes: list<string>, max_history_months?: int|null, max_write_amount_cents?: int|null, max_writes_per_day?: int|null, hide_notes?: bool, instructions?: string|null}  $attributes
     * @return array{token: self, access_token: string, refresh_token: string, expires_in: int}
     */
    public static function generateOAuth(User $user, McpOAuthClient $client, array $attributes, int $ttlSeconds = 2592000): array
    {
        $accessToken = 'fn_mcp_'.Str::random(40);
        $refreshToken = 'fn_mcpr_'.Str::random(48);
        $scopes = array_values(array_intersect($attributes['scopes'], self::allScopeKeys()));
        $hasWrite = array_intersect($scopes, array_keys(self::WRITE_SCOPES)) !== [];

        /** @var self $token */
        $token = self::query()->create([
            'user_id' => $user->id,
            'name' => mb_substr($attributes['name'], 0, 80),
            'token_hash' => hash('sha256', $accessToken),
            'token_prefix' => substr($accessToken, 0, 14),
            'oauth_client_id' => $client->client_id,
            'refresh_token_hash' => hash('sha256', $refreshToken),
            'scopes' => $scopes,
            'max_history_months' => $attributes['max_history_months'] ?? null,
            'max_write_amount_cents' => $hasWrite
                ? self::clampWriteAmount($attributes['max_write_amount_cents'] ?? null)
                : null,
            'max_writes_per_day' => $hasWrite
                ? self::clampWritesPerDay($attributes['max_writes_per_day'] ?? null)
                : null,
            'hide_notes' => (bool) ($attributes['hide_notes'] ?? false),
            'instructions' => isset($attributes['instructions']) && trim($attributes['instructions']) !== ''
                ? trim($attributes['instructions'])
                : null,
            'expires_at' => now()->addSeconds($ttlSeconds),
        ]);

        return [
            'token' => $token,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $ttlSeconds,
        ];
    }

    /**
     * Rotaciona access_token e refresh_token mantendo escopos e preferências do usuário.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     */
    public function rotateOAuthTokens(int $ttlSeconds = 2592000): array
    {
        $accessToken = 'fn_mcp_'.Str::random(40);
        $refreshToken = 'fn_mcpr_'.Str::random(48);

        $this->update([
            'token_hash' => hash('sha256', $accessToken),
            'token_prefix' => substr($accessToken, 0, 14),
            'refresh_token_hash' => hash('sha256', $refreshToken),
            'expires_at' => now()->addSeconds($ttlSeconds),
        ]);

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $ttlSeconds,
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function hasAnyWriteScope(): bool
    {
        return $this->writeScopes() !== [];
    }

    /** @return list<string> */
    public function writeScopes(): array
    {
        return array_values(array_intersect($this->scopes ?? [], array_keys(self::WRITE_SCOPES)));
    }

    public function effectiveMaxWriteAmountCents(): int
    {
        return self::clampWriteAmount($this->max_write_amount_cents);
    }

    public function effectiveMaxWritesPerDay(): int
    {
        return self::clampWritesPerDay($this->max_writes_per_day);
    }

    public function writesToday(): int
    {
        return $this->writeLogs()
            ->where('created_at', '>=', CarbonImmutable::today()->startOfDay())
            ->count();
    }

    public static function clampWriteAmount(?int $cents): int
    {
        if ($cents === null || $cents <= 0) {
            return self::DEFAULT_MAX_WRITE_AMOUNT_CENTS;
        }

        return min($cents, self::HARD_MAX_WRITE_AMOUNT_CENTS);
    }

    public static function clampWritesPerDay(?int $count): int
    {
        if ($count === null || $count <= 0) {
            return self::DEFAULT_MAX_WRITES_PER_DAY;
        }

        return min($count, self::HARD_MAX_WRITES_PER_DAY);
    }

    /** @return HasMany<McpWriteLog, $this> */
    public function writeLogs(): HasMany
    {
        return $this->hasMany(McpWriteLog::class, 'mcp_token_id');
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
