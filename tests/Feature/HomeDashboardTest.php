<?php

use App\Livewire\Home;
use App\Models\Account;
use App\Models\CreditCard;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-22 10:00');
    $this->actingAs($this->user = User::factory()->create());

    $this->account = Account::create(['name' => 'Nubank', 'type' => 'checking', 'color' => '#820ad1', 'initial_balance' => 100000]);
    $this->card = CreditCard::create(['name' => 'Inter', 'brand' => 'mastercard', 'limit' => 500000, 'closing_day' => 10, 'due_day' => 18, 'color' => '#ec7000']);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('exibe contas, cartões com disponível e fatura atual, e evolução do saldo de 6 meses', function () {
    Transaction::factory()->create([
        'account_id' => $this->account->id,
        'type' => 'income',
        'amount' => 50000,
        'description' => 'Freela',
        'date' => today(),
        'paid_at' => today(),
    ]);
    app(InvoiceService::class)->createPurchase($this->card, 'Mercado', null, today(), 12500);

    Livewire::test(Home::class)
        ->assertSee('Saldo geral')
        ->assertSee('Minhas contas')
        ->assertSee('Nubank')
        ->assertSee('Conta corrente')
        ->assertSee('Gerenciar contas')
        ->assertSee('Meus cartões')
        ->assertSee('Inter')
        ->assertSee('Disponível')
        ->assertSee('Fatura atual')
        ->assertSee('Gerenciar cartões')
        ->assertSee('Evolução do saldo')
        ->assertViewHas('balanceChart', fn (array $chart) => $chart['type'] === 'line'
            && ($chart['legend'] ?? true) === false
            && count($chart['data']['labels']) === 6
            && count($chart['data']['datasets']) === 1
            && $chart['data']['datasets'][0]['label'] === 'Total')
        ->assertDontSee('Orçamentos')
        ->assertDontSee('Receitas × despesas')
        ->assertDontSee('Últimos lançamentos')
        ->assertDontSee('Separado do saldo geral');
});

it('exibe contas a pagar e receber antes do gráfico de evolução do saldo', function () {
    Transaction::factory()->pending()->create([
        'account_id' => $this->account->id,
        'type' => 'expense',
        'amount' => 20000,
        'description' => 'Internet',
        'date' => today()->addDays(2),
    ]);

    Livewire::test(Home::class)
        ->assertSeeInOrder(['Minhas contas', 'Meus cartões', 'Contas a pagar e receber', 'Evolução do saldo']);
});

it('usa o saldo previsto para o fim do mês no último ponto de evolução do saldo', function () {
    Transaction::factory()->pending()->create([
        'account_id' => $this->account->id,
        'type' => 'income',
        'amount' => 300000,
        'description' => 'Salário fim do mês',
        'date' => today()->endOfMonth(),
    ]);

    Livewire::test(Home::class)
        ->assertViewHas('balanceChart', function (array $chart) {
            $labels = $chart['data']['labels'];
            $data = $chart['data']['datasets'][0]['data'];

            return str_ends_with($labels[5], '(prev.)')
                && $data[5] === 400000; // 1000 inicial + 3000 previsto
        });
});
