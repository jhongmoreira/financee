<?php

use App\Models\Account;
use App\Models\McpToken;
use App\Models\McpWriteLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;

function mcpAdjust(string $plain, array $args): array
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'adjust_account_balance', 'arguments' => $args],
    ], ['Authorization' => 'Bearer '.$plain])->assertOk()->json();
}

function mcpAdjustData(array $response): array
{
    expect($response['result']['isError'])->toBeFalse();

    return json_decode($response['result']['content'][0]['text'], true);
}

function mcpAdjustAccount(array $attributes = []): Account
{
    return Account::query()->forceCreate($attributes + [
        'user_id' => Auth::id(),
        'name' => 'Nubank',
        'type' => 'checking',
        'initial_balance' => 100000,
        'color' => '#8b5cf6',
        'include_in_total' => true,
    ]);
}

function mcpAdjustToken(User $user, array $scopes): string
{
    return McpToken::generate($user, [
        'name' => 'Token',
        'scopes' => $scopes,
        'max_write_amount_cents' => 200000,
    ])['plain'];
}

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-22 12:00:00');
    $this->user = User::factory()->create();
    Auth::setUser($this->user);
    $this->account = mcpAdjustAccount();
    $this->plain = mcpAdjustToken($this->user, ['accounts', 'transactions:write']);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('ajusta o saldo para cima e para baixo, inclusive negativo, com auditoria', function () {
    $data = mcpAdjustData(mcpAdjust($this->plain, ['account_id' => $this->account->id, 'balance_brl' => 1234.56]));

    expect($data['status'])->toBe('adjusted')
        ->and($data['previous_balance']['cents'])->toBe(100000)
        ->and($data['difference']['cents'])->toBe(23456)
        ->and($data['balance']['cents'])->toBe(123456);

    $up = Transaction::query()->findOrFail($data['adjustment_id']);
    expect($up->type)->toBe('income')
        ->and($up->is_adjustment)->toBeTrue()
        ->and($up->amount)->toBe(23456)
        ->and($up->date->toDateString())->toBe('2026-12-22')
        ->and($up->paid_at?->toDateString())->toBe('2026-12-22');

    $data = mcpAdjustData(mcpAdjust($this->plain, ['account_id' => $this->account->id, 'balance_cents' => -5000]));
    expect(Transaction::query()->findOrFail($data['adjustment_id'])->type)->toBe('expense');

    app(AccountBalanceService::class)->flush();
    expect($this->account->balance())->toBe(-5000)
        ->and(McpWriteLog::query()->where('tool', 'adjust_account_balance')->orderBy('id')->pluck('amount_cents')->all())->toBe([23456, 128456]);
});

it('não cria lançamento quando o saldo já está correto', function () {
    $data = mcpAdjustData(mcpAdjust($this->plain, ['account_id' => $this->account->id, 'balance_brl' => 1000]));

    expect($data['status'])->toBe('unchanged')
        ->and($data['adjustment_id'])->toBeNull()
        ->and(Transaction::query()->count())->toBe(0)
        ->and(McpWriteLog::query()->count())->toBe(0);
});

it('aplica o limite do token à diferença, não ao saldo final', function () {
    $rich = mcpAdjustAccount(['initial_balance' => 5000000]);

    mcpAdjustData(mcpAdjust($this->plain, ['account_id' => $rich->id, 'balance_cents' => 5200000]));
    $response = mcpAdjust($this->plain, ['account_id' => $rich->id, 'balance_cents' => 5400001]);

    expect($response['result']['isError'])->toBeTrue()
        ->and($response['result']['content'][0]['text'])->toContain('acima do limite')
        ->and(Transaction::query()->count())->toBe(1);
});

it('recusa conta arquivada, de outro usuário e parâmetros inválidos', function () {
    $archived = mcpAdjustAccount(['archived_at' => now()]);
    Auth::setUser(User::factory()->create());
    $foreign = mcpAdjustAccount();
    Auth::setUser($this->user);

    foreach ([
        ['account_id' => $archived->id, 'balance_brl' => 10],
        ['account_id' => $foreign->id, 'balance_brl' => 10],
        ['balance_brl' => 10],
        ['account_id' => $this->account->id],
        ['account_id' => $this->account->id, 'balance_brl' => 10, 'balance_cents' => 1000],
        ['account_id' => $this->account->id, 'balance_brl' => 'abc'],
        ['account_id' => $this->account->id, 'balance_cents' => 10.5],
        ['account_id' => $this->account->id, 'balance_brl' => 1e30],
    ] as $args) {
        expect(mcpAdjust($this->plain, $args)['result']['isError'])->toBeTrue();
    }

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0);
});

it('exige escopo de escrita e só revela o saldo anterior com acesso a contas', function () {
    $args = ['account_id' => $this->account->id, 'balance_brl' => 900];

    expect(mcpAdjust(mcpAdjustToken($this->user, ['accounts', 'transactions']), $args)['error']['code'])->toBe(-32003);

    $data = mcpAdjustData(mcpAdjust(mcpAdjustToken($this->user, ['transactions:write']), $args));
    expect($data['status'])->toBe('adjusted')
        ->and($data)->not->toHaveKeys(['previous_balance'])
        ->and($data)->not->toHaveKey('difference');
});
