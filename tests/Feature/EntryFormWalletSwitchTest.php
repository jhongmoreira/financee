<?php

use App\Livewire\Accounts\Index as AccountsIndex;
use App\Livewire\EntryForm;
use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\Recurrence;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\RecurrenceService;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00');
    $this->actingAs(User::factory()->create());
    $this->account = Account::create(['name' => 'Conta', 'type' => 'checking', 'color' => '#059669', 'initial_balance' => 500000]);
    $this->other = Account::create(['name' => 'Poupança', 'type' => 'savings', 'color' => '#0284c7', 'initial_balance' => 100000]);
    $this->card = CreditCard::create(['name' => 'Roxinho', 'brand' => 'mastercard', 'limit' => 300000, 'closing_day' => 3, 'due_day' => 10, 'color' => '#820ad1', 'payment_account_id' => $this->account->id]);
    $this->food = Category::create(['type' => 'expense', 'name' => 'Alimentação', 'icon' => 'shopping-cart', 'color' => '#ea580c']);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('edita lançamento avulso da conta e move para o cartão', function () {
    $t = Transaction::factory()->create(['account_id' => $this->account->id, 'amount' => 5000, 'date' => '2026-11-10', 'paid_at' => '2026-11-10', 'category_id' => $this->food->id]);

    Livewire::test(EntryForm::class)->call('edit', 'expense', $t->id)
        ->call('selectCard', (string) $this->card->id)
        ->assertSet('kind', 'card')
        ->call('save')->assertHasNoErrors();

    $t->refresh();
    expect($t->account_id)->toBeNull()
        ->and($t->credit_card_id)->toBe($this->card->id)
        ->and($t->type)->toBe('expense')
        ->and($t->invoice->reference_month)->toBe('2026-12') // compra 10/11, depois do fechamento de 03/11 → fatura que vence em 10/12
        ->and($this->account->fresh()->balance())->toBe(500000); // saiu da conta: saldo volta
});

it('edita compra avulsa do cartão e move para a conta', function () {
    $t = app(InvoiceService::class)->createPurchase($this->card, 'Mercado', $this->food->id, CarbonImmutable::parse('2026-11-10'), 7000)->first();

    Livewire::test(EntryForm::class)->call('edit', 'card', $t->id)
        ->assertSet('kind', 'card')
        ->call('selectAccount', (string) $this->other->id)
        ->assertSet('kind', 'expense')
        ->call('save')->assertHasNoErrors();

    $t->refresh();
    expect($t->credit_card_id)->toBeNull()
        ->and($t->invoice_id)->toBeNull()
        ->and($t->account_id)->toBe($this->other->id)
        ->and($t->type)->toBe('expense')
        ->and($this->other->fresh()->balance())->toBe(93000)
        ->and($this->card->fresh()->usedLimit())->toBe(0);
});

it('estorno no cartão movido para a conta vira receita', function () {
    $income = Category::create(['type' => 'income', 'name' => 'Outros', 'icon' => 'banknotes', 'color' => '#16a34a']);
    $t = app(InvoiceService::class)->createPurchase($this->card, 'Estorno', null, CarbonImmutable::parse('2026-11-10'), 2000, isRefund: true)->first();

    Livewire::test(EntryForm::class)->call('edit', 'card', $t->id)
        ->call('selectAccount', (string) $this->account->id)
        ->assertSet('kind', 'income')
        ->set('category_id', (string) $income->id)
        ->call('save')->assertHasNoErrors();

    expect($t->fresh())->type->toBe('income')->credit_card_id->toBeNull()->account_id->toBe($this->account->id);
});

it('parcelamento no cartão não pode ser movido para conta na edição', function () {
    $items = app(InvoiceService::class)->createPurchase($this->card, 'TV', null, CarbonImmutable::parse('2026-11-10'), 90000, 3);

    Livewire::test(EntryForm::class)->call('edit', 'card', $items->first()->id)
        ->call('selectAccount', (string) $this->account->id)
        ->assertSet('kind', 'card')
        ->call('save')->assertHasNoErrors();

    expect(Transaction::whereNotNull('credit_card_id')->count())->toBe(3)
        ->and(Transaction::whereNotNull('account_id')->count())->toBe(0);
});

it('parcelamento e fixo em conta não podem ser movidos para o cartão na edição', function () {
    $plan = app(RecurrenceService::class)->createAccountInstallments('expense', 'Boleto', 30000, 3, CarbonImmutable::parse('2026-11-20'), $this->account->id, null, false);
    $installment = Transaction::where('installment_plan_id', $plan->id)->orderBy('installment_number')->first();

    $recurrence = Recurrence::create(['type' => 'expense', 'description' => 'Aluguel', 'amount' => 150000, 'account_id' => $this->account->id, 'frequency' => 'monthly', 'start_date' => '2026-11-20']);
    app(RecurrenceService::class)->generate($recurrence);
    $fixed = Transaction::where('recurrence_id', $recurrence->id)->orderBy('date')->first();

    foreach ([$installment, $fixed] as $t) {
        Livewire::test(EntryForm::class)->call('edit', 'expense', $t->id)
            ->call('selectCard', (string) $this->card->id)
            ->assertSet('kind', 'expense')
            ->call('save')->assertHasNoErrors();

        expect($t->fresh())->credit_card_id->toBeNull()->account_id->toBe($this->account->id);
    }

    expect(Transaction::whereNotNull('credit_card_id')->count())->toBe(0);
});

it('editar receita avulsa mantém o tipo receita', function () {
    $t = Transaction::factory()->income()->create(['account_id' => $this->account->id, 'amount' => 9000, 'date' => '2026-11-10', 'paid_at' => '2026-11-10']);

    Livewire::test(EntryForm::class)->call('edit', 'income', $t->id)
        ->set('amount', 9500)
        ->call('save')->assertHasNoErrors();

    expect($t->fresh())->type->toBe('income')->amount->toBe(9500);
});

it('remover a repetição de um parcelado no cartão lança à vista', function () {
    Livewire::test(EntryForm::class)->call('open', 'card')
        ->call('stepInstallments', 1)->call('stepInstallments', 1)
        ->assertSet('installments', 3)->assertSet('repeat', 'installments')
        ->call('setRepeat', 'none')
        ->assertSet('installments', 1)
        ->set('amount', 4200)->set('description', 'À vista')
        ->call('save')->assertHasNoErrors();

    expect(Transaction::count())->toBe(1)
        ->and(Transaction::first())->amount->toBe(4200)->installment_total->toBeNull();
});

it('trocar para a aba Receita no cartão (estorno) zera parcelas e repetição', function () {
    Livewire::test(EntryForm::class)->call('open', 'card')
        ->call('setRepeat', 'fixed')
        ->call('selectTab', 'income')
        ->assertSet('is_refund', true)
        ->assertSet('repeat', 'none')
        ->assertSet('installments', 1);
});

it('escolher cartão na aba Receita vira estorno sem repetição', function () {
    Livewire::test(EntryForm::class)->call('open', 'income')
        ->call('setRepeat', 'installments')
        ->call('selectCard', (string) $this->card->id)
        ->assertSet('kind', 'card')
        ->assertSet('is_refund', true)
        ->assertSet('repeat', 'none')
        ->assertSet('installments', 1);
});

it('ajuste rápido de saldo em Contas atua na conta escolhida, mesmo após abrir a edição de outra', function () {
    Livewire::test(AccountsIndex::class)
        ->call('edit', $this->other->id)          // abre a edição da Poupança
        ->call('openQuickAdjust', $this->account->id) // e ajusta a Conta pelo lápis
        ->assertSet('adjustingId', $this->account->id)
        ->assertSet('editingId', $this->other->id)
        ->set('real_balance', 510000)
        ->call('adjustBalance')
        ->assertSet('adjustingId', null)
        ->assertSet('editingId', null);

    expect($this->account->fresh()->balance())->toBe(510000)
        ->and($this->other->fresh()->balance())->toBe(100000);
});

it('modal de ajuste rápido mostra a conta que está sendo ajustada', function () {
    Livewire::test(AccountsIndex::class)
        ->call('openQuickAdjust', $this->other->id)
        ->assertViewHas('adjusting', fn ($a) => $a?->id === $this->other->id)
        ->assertViewHas('editing', null);
});
