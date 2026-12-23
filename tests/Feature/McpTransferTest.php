<?php

use App\Mcp\McpTools;
use App\Models\Account;
use App\Models\McpToken;
use App\Models\McpWriteLog;
use App\Models\Transfer;
use App\Models\User;
use App\Services\AccountBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

function mcpTransferCall(string $plain, string $tool, array $args = []): array
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $args],
    ], ['Authorization' => 'Bearer '.$plain])->assertOk()->json();
}

function mcpTransferAccount(array $attributes = []): Account
{
    return Account::query()->forceCreate($attributes + [
        'user_id' => Auth::id(),
        'name' => 'Conta',
        'type' => 'checking',
        'initial_balance' => 100000,
        'color' => '#8b5cf6',
        'include_in_total' => true,
    ]);
}

function mcpTransferData(array $response): array
{
    expect($response['result']['isError'])->toBeFalse();

    return json_decode($response['result']['content'][0]['text'], true);
}

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-22 12:00:00');
    $this->user = User::factory()->create();
    Auth::setUser($this->user);
    $this->from = mcpTransferAccount(['name' => 'Nubank']);
    $this->to = mcpTransferAccount(['name' => 'Itaú']);
    $this->plain = McpToken::generate($this->user, [
        'name' => 'Escrita',
        'scopes' => ['accounts', 'transactions', 'transactions:write'],
        'max_write_amount_cents' => 100000,
    ])['plain'];
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('transfere entre contas, move os saldos e registra auditoria', function () {
    $balances = app(AccountBalanceService::class);
    $before = $balances->current();

    $data = mcpTransferData(mcpTransferCall($this->plain, 'create_transfer', [
        'from_account_id' => $this->from->id,
        'to_account_id' => $this->to->id,
        'amount_brl' => 150.25,
    ]));

    expect($data['transfer']['amount']['cents'])->toBe(15025)
        ->and($data['transfer']['is_paid'])->toBeTrue()
        ->and($data['transfer']['date'])->toBe('2026-12-22')
        ->and($data['transfer']['from_account'])->toBe('Nubank')
        ->and($data['transfer']['to_account'])->toBe('Itaú');

    $balances->flush();
    $after = $balances->current();
    expect($after[$this->from->id])->toBe($before[$this->from->id] - 15025)
        ->and($after[$this->to->id])->toBe($before[$this->to->id] + 15025)
        ->and(McpWriteLog::query()->where('tool', 'create_transfer')->sole()->amount_cents)->toBe(15025);
});

it('deixa transferência futura pendente e lista por mês e conta', function () {
    mcpTransferCall($this->plain, 'create_transfer', [
        'from_account_id' => $this->from->id, 'to_account_id' => $this->to->id, 'amount_cents' => 5000, 'date' => '2027-01-31',
    ]);
    $third = mcpTransferAccount([]);

    $list = mcpTransferData(mcpTransferCall($this->plain, 'list_transfers', ['month' => '2027-01', 'account_id' => $this->to->id]));
    expect($list['total'])->toBe(1)
        ->and($list['transfers'][0]['is_paid'])->toBeFalse()
        ->and(mcpTransferData(mcpTransferCall($this->plain, 'list_transfers', ['month' => '2026-12']))['total'])->toBe(0)
        ->and(mcpTransferData(mcpTransferCall($this->plain, 'list_transfers', ['account_id' => $third->id]))['total'])->toBe(0);
});

it('recusa mesma conta, conta arquivada, conta de outro usuário e valor acima do limite', function () {
    $archived = mcpTransferAccount(['archived_at' => now()]);
    $other = User::factory()->create();
    Auth::setUser($other);
    $foreign = mcpTransferAccount([]);
    Auth::setUser($this->user);

    foreach ([
        ['to_account_id' => $this->from->id],
        ['to_account_id' => $archived->id],
        ['to_account_id' => $foreign->id],
        ['amount_brl' => 1000.01],
        ['amount_brl' => 0],
        ['is_paid' => 'sim'],
    ] as $override) {
        $response = mcpTransferCall($this->plain, 'create_transfer', $override + [
            'from_account_id' => $this->from->id, 'to_account_id' => $this->to->id, 'amount_brl' => 10,
        ]);
        expect($response['result']['isError'])->toBeTrue();
    }

    expect(Transfer::withoutGlobalScopes()->count())->toBe(0);
});

it('bloqueia transferência em token somente leitura', function () {
    $readOnly = McpToken::generate($this->user, ['name' => 'Leitura', 'scopes' => ['transactions']])['plain'];

    expect(mcpTransferCall($readOnly, 'create_transfer')['error']['code'])->toBe(-32003);
});

it('registra no log os erros internos das tools', function () {
    Exceptions::fake();
    $this->partialMock(McpTools::class, fn ($mock) => $mock->shouldReceive('call')->andThrow(new RuntimeException('falha')));

    expect(mcpTransferCall($this->plain, 'list_accounts')['result']['isError'])->toBeTrue();
    Exceptions::assertReported(RuntimeException::class);
});

it('usa transação IMMEDIATE: ler e gravar não falha quando há outra escrita concorrente', function () {
    $path = tempnam(sys_get_temp_dir(), 'fin');
    $config = ['database' => $path, 'busy_timeout' => 50] + config('database.connections.sqlite');
    config(['database.connections.a' => $config, 'database.connections.b' => $config]);

    try {
        $a = DB::connection('a');
        $b = DB::connection('b');
        $a->statement('create table contador (n integer)');
        $a->table('contador')->insert(['n' => 1]);

        $a->transaction(function () use ($a, $b) {
            $n = $a->table('contador')->value('n');
            // A segunda conexão não consegue gravar no meio: a primeira já tem o lock.
            expect(fn () => $b->table('contador')->update(['n' => 50]))->toThrow(Exception::class, 'locked');
            $a->table('contador')->update(['n' => $n + 1]);
        });

        expect($b->table('contador')->value('n'))->toBe(2);
    } finally {
        DB::purge('a');
        DB::purge('b');
        array_map(fn ($suffix) => @unlink($path.$suffix), ['', '-wal', '-shm']);
    }
});
