<?php

use App\Livewire\Home;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs($this->user = User::factory()->create());

    $account = Account::create(['name' => 'Corrente', 'type' => 'checking', 'color' => '#059669']);

    Transaction::create([
        'account_id' => $account->id,
        'type' => 'income',
        'amount' => 500000,
        'description' => 'Salário',
        'date' => today(),
        'paid_at' => today(),
    ]);

    Transaction::create([
        'account_id' => $account->id,
        'type' => 'expense',
        'amount' => 150000,
        'description' => 'Mercado',
        'date' => today(),
        'paid_at' => today(),
    ]);
});

it('exibe gráfico de linhas por padrão com os últimos 6 meses', function () {
    Livewire::test(Home::class)
        ->assertSet('historyChartType', 'line')
        ->assertViewHas('historyChart', fn (array $chart) => $chart['type'] === 'line'
            && count($chart['data']['labels']) === 6
            && $chart['data']['datasets'][0]['label'] === 'Receitas'
            && $chart['data']['datasets'][1]['label'] === 'Despesas')
        ->assertSee('Alternar para gráfico de barras');
});

it('alterna para barras, persiste a escolha e volta para linhas', function () {
    Livewire::test(Home::class)
        ->call('toggleHistoryChartType')
        ->assertSet('historyChartType', 'bar')
        ->assertViewHas('historyChart', fn (array $chart) => $chart['type'] === 'bar'
            && count($chart['data']['labels']) === 6)
        ->assertSee('Alternar para gráfico de linhas');

    expect($this->user->fresh()->setting('home_history_chart_type'))->toBe('bar');

    Livewire::test(Home::class)
        ->assertSet('historyChartType', 'bar')
        ->call('toggleHistoryChartType')
        ->assertSet('historyChartType', 'line')
        ->assertViewHas('historyChart', fn (array $chart) => $chart['type'] === 'line');

    expect($this->user->fresh()->setting('home_history_chart_type'))->toBe('line');
});

it('faz fallback para gráfico de linhas quando a preferência salva é inválida', function () {
    $this->user->updateSetting('home_history_chart_type', 'pie');

    Livewire::test(Home::class)
        ->assertSet('historyChartType', 'line')
        ->assertViewHas('historyChart', fn (array $chart) => $chart['type'] === 'line');
});
