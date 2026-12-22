<?php

use App\Livewire\CustomizeHome;
use App\Livewire\Home;
use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\Transaction;
use App\Models\User;
use App\Support\HomeCards;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-22 10:00');
    $this->actingAs($this->user = User::factory()->create());

    $this->account = Account::create(['name' => 'Nubank', 'type' => 'checking', 'color' => '#820ad1', 'initial_balance' => 100000]);
    $this->card = CreditCard::create(['name' => 'Inter', 'brand' => 'mastercard', 'limit' => 500000, 'closing_day' => 10, 'due_day' => 18, 'color' => '#ec7000']);
    $this->food = Category::create(['type' => 'expense', 'name' => 'Alimentação', 'icon' => 'shopping-cart', 'color' => '#ea580c']);
    $this->salary = Category::create(['type' => 'income', 'name' => 'Salário', 'icon' => 'briefcase', 'color' => '#059669']);

    Transaction::factory()->create(['account_id' => $this->account->id, 'category_id' => $this->food->id, 'type' => 'expense', 'amount' => 15000, 'description' => 'Mercado', 'date' => today(), 'paid_at' => today()]);
    Transaction::factory()->create(['account_id' => $this->account->id, 'category_id' => $this->salary->id, 'type' => 'income', 'amount' => 500000, 'description' => 'Salário', 'date' => today(), 'paid_at' => today()]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('usa o layout atual como padrão para novos usuários', function () {
    expect(HomeCards::enabledKeys(null))->toBe(['accounts', 'cards', 'pending', 'balance_chart']);

    $this->get('/customizar-inicio')->assertOk()->assertSee('Customizar tela inicial');

    Livewire::test(Home::class)
        ->assertSee('Minhas contas')
        ->assertSee('Meus cartões')
        ->assertSee('Evolução do saldo')
        ->assertSee('Customize os cards da sua tela inicial')
        ->assertDontSee('Receitas × despesas')
        ->assertDontSee('Resultado mensal')
        ->assertDontSee('Últimos lançamentos');
});

it('permite desligar o gráfico de saldo, ativar outros gráficos e reordenar', function () {
    Livewire::test(CustomizeHome::class)
        ->call('toggle', 'balance_chart')
        ->call('toggle', 'income_expense_chart')
        ->call('toggle', 'monthly_result_chart')
        ->call('toggle', 'projection_chart')
        ->call('toggle', 'category_chart')
        ->call('toggle', 'income_category_chart')
        ->call('toggle', 'recent')
        ->call('setIncomeExpenseStyle', 'bar')
        ->call('setBalanceChartMode', 'accounts')
        ->call('moveUp', 'income_expense_chart');

    Livewire::test(Home::class)
        ->assertDontSee('Evolução do saldo')
        ->assertSee('Receitas × despesas')
        ->assertSee('Resultado mensal')
        ->assertSee('Previsão de saldo')
        ->assertSee('Despesas de dezembro')
        ->assertSee('Receitas de dezembro')
        ->assertSee('Últimos lançamentos')
        ->assertViewHas('incomeExpenseChart', fn (array $chart) => $chart['type'] === 'bar');
});

it('permite exibir evolução do saldo por conta ou restaurar o padrão', function () {
    Livewire::test(CustomizeHome::class)
        ->call('setBalanceChartMode', 'accounts');

    Livewire::test(Home::class)
        ->assertViewHas('balanceChart', fn (array $chart) => ($chart['legend'] ?? false) === true && count($chart['data']['datasets']) === 2);

    Livewire::test(CustomizeHome::class)
        ->call('resetDefaults')
        ->assertSet('balanceChartMode', 'total')
        ->assertSet('incomeExpenseStyle', 'line');

    expect(HomeCards::enabledKeys($this->user->fresh()->setting('home_cards')))
        ->toBe(['accounts', 'cards', 'pending', 'balance_chart']);
});

it('sanitiza chaves inválidas ou duplicadas em home_cards', function () {
    $resolved = HomeCards::resolve([
        ['key' => 'inexistente', 'enabled' => true],
        ['key' => 'recent', 'enabled' => true],
        ['key' => 'recent', 'enabled' => false],
        'lixo',
    ]);

    expect($resolved[0])->toBe(['key' => 'recent', 'enabled' => true])
        ->and(collect($resolved)->pluck('key')->unique()->count())->toBe(count(HomeCards::DEFINITIONS));
});
