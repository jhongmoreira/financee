<?php

use App\Livewire\Transactions\Index as Statement;
use App\Models\Account;
use App\Models\CreditCard;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\RecurrenceService;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-22 10:00');
    $this->actingAs($this->user = User::factory()->create());
    $this->account = Account::create(['name' => 'Nuconta', 'type' => 'checking', 'color' => '#820ad1', 'initial_balance' => 100000]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('calcula entradas, saídas, saldo acumulado e previsto como no Organizze', function () {
    // Mês anterior (efetivado): +200 -> saldo acumulado começa em 1200
    Transaction::factory()->income()->create(['account_id' => $this->account->id, 'amount' => 20000, 'date' => '2026-11-10', 'paid_at' => '2026-11-10']);

    // Dezembro: efetivados +500 e -150; pendentes +300 e -50
    Transaction::factory()->income()->create(['account_id' => $this->account->id, 'amount' => 50000, 'date' => '2026-12-05', 'paid_at' => '2026-12-05']);
    Transaction::factory()->create(['account_id' => $this->account->id, 'amount' => 15000, 'date' => '2026-12-08', 'paid_at' => '2026-12-08']);
    Transaction::factory()->income()->pending()->create(['account_id' => $this->account->id, 'amount' => 30000, 'date' => '2026-12-28']);
    Transaction::factory()->pending()->create(['account_id' => $this->account->id, 'amount' => 5000, 'date' => '2026-12-29']);

    Livewire::test(Statement::class)
        ->set('month', '2026-12')
        ->assertViewHas('prevMonthLabel', 'Novembro')
        ->assertViewHas('currentMonthLabel', 'Dezembro')
        ->assertViewHas('nextMonthLabel', 'Jan. 27')
        ->assertViewHas('summaryBar', fn (array $bar) => $bar['income_paid'] === 50000
            && $bar['expense_paid'] === 15000
            && $bar['real_balance'] === 155000 // 1000 + 200 + 500 - 150
            && $bar['income_expected'] === 80000
            && $bar['expense_expected'] === 20000
            && $bar['projected_balance'] === 180000); // 1550 + 300 - 50
});

it('exibe fixos virtuais em anos distantes sem gravar linhas no banco', function () {
    $recurrence = Recurrence::create([
        'type' => 'income',
        'description' => 'Salário',
        'amount' => 500000,
        'account_id' => $this->account->id,
        'frequency' => 'monthly',
        'start_date' => '2026-12-05',
    ]);
    app(RecurrenceService::class)->generate($recurrence);

    $realCountBefore = Transaction::count();

    Livewire::test(Statement::class)
        ->set('month', '2030-03')
        ->assertSee('Salário')
        ->assertSee('previsto')
        ->assertViewHas('summaryBar', fn (array $bar) => $bar['income_expected'] === 500000
            && $bar['projected_balance'] > 100000);

    // Nenhuma linha nova foi gravada no banco ao navegar para 2030
    expect(Transaction::count())->toBe($realCountBefore);
});

it('só conta compras no cartão como saída efetivada quando a fatura é paga', function () {
    $card = CreditCard::create(['name' => 'Cartão', 'brand' => 'visa', 'limit' => 500000, 'closing_day' => 3, 'due_day' => 10, 'color' => '#7c3aed']);
    $invoices = app(InvoiceService::class);
    // Compra em 15/11 cai na fatura que vence em 10/12
    $invoices->createPurchase($card, 'Mercado', null, CarbonImmutable::parse('2026-11-15'), 40000);
    Transaction::factory()->create(['account_id' => $this->account->id, 'amount' => 15000, 'date' => '2026-12-08', 'paid_at' => '2026-12-08']);

    $bar = fn () => Livewire::test(Statement::class)->set('month', '2026-12')->viewData('summaryBar');

    expect($bar()['expense_paid'])->toBe(15000)
        ->and($bar()['expense_expected'])->toBe(55000);

    $dec = $invoices->byReference($card, '2026-12');
    $invoices->pay($dec, $this->account, 10000, CarbonImmutable::parse('2026-12-10'));
    expect($bar()['expense_paid'])->toBe(25000); // pagamento parcial

    $invoices->pay($dec, $this->account, 30000, CarbonImmutable::parse('2026-12-10'));
    expect($bar()['expense_paid'])->toBe(55000)
        ->and($bar()['expense_expected'])->toBe(55000);
});
