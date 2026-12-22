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

/*
 * Fixos "virtuais" (além do horizonte de materialização) no cartão devem cair no mês
 * do VENCIMENTO da fatura, nunca duplicar nem pular meses na virada horizonte → virtual.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-22 10:00'); // horizonte = 31/12/2027
    $this->actingAs(User::factory()->create());
    $this->account = Account::create(['name' => 'Conta', 'type' => 'checking', 'color' => '#059669', 'initial_balance' => 0]);
    $this->card = CreditCard::create(['name' => 'Roxinho', 'brand' => 'mastercard', 'limit' => 900000, 'closing_day' => 3, 'due_day' => 10, 'color' => '#820ad1']);
    $this->recurrences = app(RecurrenceService::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function cardSubscription(CreditCard $card, string $start = '2026-12-05', ?string $end = null): Recurrence
{
    $recurrence = Recurrence::create([
        'type' => 'expense', 'description' => 'Streaming', 'amount' => 3990,
        'credit_card_id' => $card->id, 'frequency' => 'monthly', 'start_date' => $start, 'end_date' => $end,
    ]);
    app(RecurrenceService::class)->generate($recurrence);

    return $recurrence->fresh();
}

/** Quantas cobranças (reais + virtuais) do fixo caem no mês, pelo vencimento da fatura. */
function chargesInMonth(Recurrence $recurrence, string $month): int
{
    $m = CarbonImmutable::parse($month.'-01');
    $real = Transaction::query()->where('recurrence_id', $recurrence->id)->inMonth($m)->count();
    $virtual = app(RecurrenceService::class)->virtualOccurrencesForMonth($m)
        ->filter(fn (array $v) => $v['recurrence']->id === $recurrence->id)->count();

    return $real + $virtual;
}

it('calcula o vencimento igual à fatura que seria criada', function (int $closing, int $due, string $purchase) {
    $card = CreditCard::create(['name' => 'C', 'brand' => 'visa', 'limit' => 1000, 'closing_day' => $closing, 'due_day' => $due, 'color' => '#000000']);
    $service = app(InvoiceService::class);
    $date = CarbonImmutable::parse($purchase);

    $expected = $service->invoiceFor($card, $date)->due_date->toDateString();
    $before = $card->invoices()->count();

    expect($service->dueDateFor($card, $date)->toDateString())->toBe($expected)
        ->and($card->invoices()->count())->toBe($before); // não grava nada a mais
})->with([
    'antes do fechamento' => [3, 10, '2026-11-02'],
    'no dia do fechamento' => [3, 10, '2026-11-03'],
    'vence no mês seguinte' => [28, 5, '2026-11-27'],
    'depois do fechamento, 2 meses' => [28, 5, '2026-11-29'],
    'fechamento 31 em fevereiro' => [31, 8, '2027-02-27'],
    'fechamento 31 no dia 28/02' => [31, 8, '2027-02-28'],
    'virada de ano' => [20, 27, '2026-12-25'],
    'vencimento 31 em mês de 30' => [20, 31, '2026-11-05'],
]);

it('fixo no cartão: exatamente uma cobrança por mês na virada do horizonte e anos depois', function (int $closing, int $due, string $start) {
    $card = CreditCard::create(['name' => 'C', 'brand' => 'visa', 'limit' => 900000, 'closing_day' => $closing, 'due_day' => $due, 'color' => '#000000']);
    $recurrence = cardSubscription($card, $start);

    foreach (['2027-10', '2027-11', '2027-12', '2028-01', '2028-02', '2028-03', '2028-12', '2029-01', '2031-06'] as $month) {
        expect(chargesInMonth($recurrence, $month))->toBe(1, "mês {$month}");
    }
})->with([
    'fecha 3, vence 10, compra dia 5' => [3, 10, '2026-12-05'],
    'fecha 28, vence 5, compra dia 29' => [28, 5, '2026-12-29'],
    'fecha 25, vence 2, compra dia 1' => [25, 2, '2027-01-01'],
    'fecha 31, vence 8, compra dia 31' => [31, 8, '2026-12-31'],
]);

it('fixo virtual no cartão usa a data de vencimento da fatura', function () {
    $recurrence = cardSubscription($this->card);
    $items = $this->recurrences->virtualOccurrencesForMonth(CarbonImmutable::parse('2028-03-01'));

    expect($items)->toHaveCount(1)
        ->and($items->first()['recurrence']->id)->toBe($recurrence->id)
        ->and($items->first()['date']->toDateString())->toBe('2028-03-10'); // compra 05/02 → fatura fecha 03/03 → vence 10/03
});

it('fixo no cartão com data final não gera cobranças virtuais depois dela', function () {
    $recurrence = cardSubscription($this->card, '2026-12-05', '2028-02-05');

    expect(chargesInMonth($recurrence, '2028-02'))->toBe(1)  // compra 05/01 → vence 10/02
        ->and(chargesInMonth($recurrence, '2028-03'))->toBe(1) // compra 05/02 (último dia) → vence 10/03
        ->and(chargesInMonth($recurrence, '2028-04'))->toBe(0);
});

it('soma virtual acumulada bate com a soma das ocorrências virtuais mês a mês', function () {
    cardSubscription($this->card);
    Recurrence::create(['type' => 'income', 'description' => 'Salário', 'amount' => 500000, 'account_id' => $this->account->id,
        'frequency' => 'monthly', 'start_date' => '2026-12-05']);
    Recurrence::create(['type' => 'expense', 'description' => 'Aluguel', 'amount' => 150000, 'account_id' => $this->account->id,
        'frequency' => 'monthly', 'start_date' => '2026-12-10']);
    Recurrence::all()->each(fn (Recurrence $r) => $this->recurrences->generate($r));

    $income = 0;
    $expense = 0;
    $month = CarbonImmutable::parse('2028-01-01');
    for ($i = 0; $i < 18; $i++) {
        foreach ($this->recurrences->virtualOccurrencesForMonth($month) as $v) {
            $v['recurrence']->type === 'income' && ! $v['recurrence']->credit_card_id
                ? $income += $v['recurrence']->amount
                : $expense += $v['recurrence']->amount;
        }

        $totals = $this->recurrences->virtualTotalsBetween($month->endOfMonth());
        expect($totals['income'])->toBe($income, "receitas até {$month->format('Y-m')}")
            ->and($totals['expense'])->toBe($expense, "despesas até {$month->format('Y-m')}");

        $month = $month->addMonthNoOverflow();
    }
});

it('fixos de conta ou cartão arquivados não entram na previsão virtual', function () {
    cardSubscription($this->card);
    $salary = Recurrence::create(['type' => 'income', 'description' => 'Salário', 'amount' => 500000, 'account_id' => $this->account->id,
        'frequency' => 'monthly', 'start_date' => '2026-12-05']);
    $this->recurrences->generate($salary);

    $march = CarbonImmutable::parse('2028-03-01');
    expect($this->recurrences->virtualOccurrencesForMonth($march))->toHaveCount(2);

    $this->card->update(['archived_at' => now()]);
    $this->account->update(['archived_at' => now()]);

    expect($this->recurrences->virtualOccurrencesForMonth($march))->toHaveCount(0)
        ->and($this->recurrences->virtualTotalsBetween($march->endOfMonth()))->toBe(['income' => 0, 'expense' => 0, 'net' => 0]);
});

it('extrato de um mês distante mostra o fixo do cartão uma única vez', function () {
    cardSubscription($this->card);

    Livewire::test(Statement::class)->set('month', '2029-05')
        ->assertViewHas('summaryBar', fn (array $bar) => $bar['expense_expected'] === 3990);
});
