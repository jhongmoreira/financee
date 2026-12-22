<?php

namespace App\Livewire;

use App\Models\Account;
use App\Models\AccountCategory;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\InvestmentPortfolio;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Services\AccountBalanceService;
use App\Services\BudgetService;
use App\Services\ForecastService;
use App\Services\InvestmentService;
use App\Services\InvoiceService;
use App\Services\MonthSummary;
use App\Services\ReportService;
use App\Support\HomeCards;
use App\Support\Month;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Início')]
class Home extends Component
{
    /** Visão do card principal: "geral" (saldo geral) ou "patrimonio" (todas as contas + investimentos). */
    public string $balanceView = 'geral';

    /**
     * Categorias de contas marcadas no filtro do saldo (ids como texto; "0" = contas sem categoria).
     * Vazio = sem filtro.
     *
     * @var list<string>
     */
    public array $categoryFilter = [];

    public function mount(): void
    {
        $this->balanceView = Auth::user()?->setting('home_balance_view') === 'patrimonio' ? 'patrimonio' : 'geral';
        $this->categoryFilter = $this->validCategoryFilter(Auth::user()?->setting('home_account_categories'));
    }

    /** Os valores vêm do navegador: mantém só categorias do usuário e guarda a escolha. */
    public function updatedCategoryFilter(): void
    {
        $this->categoryFilter = $this->validCategoryFilter($this->categoryFilter);
        Auth::user()?->updateSetting('home_account_categories', $this->categoryFilter);
    }

    public function clearCategoryFilter(): void
    {
        $this->categoryFilter = [];
        Auth::user()?->updateSetting('home_account_categories', []);
    }

    public function toggleBalanceView(): void
    {
        $this->balanceView = $this->balanceView === 'geral' ? 'patrimonio' : 'geral';
        Auth::user()?->updateSetting('home_balance_view', $this->balanceView);
    }

    #[On('entry-saved')]
    public function refresh(): void
    {
        // re-renderiza
    }

    public function togglePaid(string $kind, int $id): void
    {
        $model = $kind === 'transfer' ? Transfer::findOrFail($id) : Transaction::findOrFail($id);
        $model->update(['paid_at' => $model->paid_at ? null : min($model->date, today())]);
        $this->dispatch('toast', message: 'Marcado como efetivado.');
    }

    public function render(
        MonthSummary $summary,
        InvoiceService $invoices,
        InvestmentService $investments,
        ReportService $reports,
        BudgetService $budgets,
        ForecastService $forecast,
    ): View {
        $month = CarbonImmutable::today()->startOfMonth();
        $user = Auth::user();
        $cardsLayout = HomeCards::enabledKeys($user?->setting('home_cards'));
        $enabled = array_flip($cardsLayout);

        $balanceChartMode = $user?->setting('home_balance_chart_mode') === 'accounts' ? 'accounts' : 'total';
        $incomeExpenseStyle = $user?->setting('home_income_expense_style') === 'bar' ? 'bar' : 'line';

        $cards = isset($enabled['cards']) ? CreditCard::query()->active()->ordered()->get() : collect();
        $currentInvoices = isset($enabled['cards'])
            ? $cards->mapWithKeys(fn (CreditCard $c) => [$c->id => $invoices->currentInvoice($c)])
            : collect();
        $invoiceSummaries = isset($enabled['cards']) ? $invoices->summaries($currentInvoices->values()) : [];
        $invoicesTotal = (int) collect($invoiceSummaries)->sum('total');
        $firstInvoice = $currentInvoices->first();
        $invoicesMonthLabel = $firstInvoice
            ? ucfirst($firstInvoice->due_date->locale('pt_BR')->translatedFormat('F'))
            : ucfirst($month->locale('pt_BR')->translatedFormat('F'));

        $pending = collect();
        if (isset($enabled['pending'])) {
            $dueInvoices = Invoice::query()->with('creditCard')
                ->whereHas('creditCard', fn ($q) => $q->whereNull('archived_at'))
                ->where('closing_date', '<=', today()->toDateString())
                ->where('due_date', '<=', today()->addDays(7)->toDateString())
                ->where('due_date', '>=', today()->subMonths(3)->toDateString())
                ->orderBy('due_date')->get();
            $dueSummaries = $invoices->summaries($dueInvoices);
            $invoiceRows = $dueInvoices->filter(fn (Invoice $i) => $dueSummaries[$i->id]['remaining'] > 0)
                ->map(fn (Invoice $i) => [
                    'kind' => 'invoice',
                    'id' => $i->id,
                    'date' => $i->due_date,
                    'description' => 'Fatura '.$i->creditCard?->name.' ('.$i->shortLabel().')',
                    'subtitle' => Month::dayLabel($i->due_date),
                    'amount' => -$dueSummaries[$i->id]['remaining'],
                    'paid' => false,
                    'overdue' => $i->due_date->isBefore(today()),
                    'icon' => 'credit-card',
                    'color' => $i->creditCard->color ?? '#7c3aed',
                    'type' => 'invoice',
                    'href' => route('cards.invoice', ['card' => $i->credit_card_id, 'mes' => $i->reference_month]),
                ]);

            $pendingTx = Transaction::query()->with(['category', 'account', 'creditCard'])->whereNull('paid_at')->whereNull('credit_card_id')
                ->where('date', '<=', today()->addDays(7)->toDateString())
                ->orderBy('date')->limit(6)->get();

            $pending = $invoiceRows->values()->concat($pendingTx->map(fn (Transaction $t) => $this->row($t)))
                ->sortBy(fn ($r) => $r['date']->toDateString())->values();
        }

        $cardsCount = isset($enabled['cards']) ? $cards->count() : CreditCard::query()->active()->count();
        $hasInvestments = isset($enabled['investments']) && InvestmentPortfolio::query()->exists();
        $investedTotal = (isset($enabled['accounts']) || isset($enabled['investments'])) ? $investments->totalValue() : 0;

        $recent = isset($enabled['recent'])
            ? Transaction::query()->with(['category', 'account', 'creditCard'])->whereNotNull('paid_at')
                ->where('date', '<=', today()->toDateString())
                ->latest('date')->latest('id')->limit(5)->get()->map(fn (Transaction $t) => $this->row($t))
            : collect();

        return view('livewire.home', [
            'cardsLayout' => $cardsLayout,
            'monthLabel' => Month::label($month),
            'total' => isset($enabled['accounts']) ? $summary->currentTotal() : 0,
            'projected' => isset($enabled['accounts']) ? $summary->projectedTotal($month) : 0,
            'accounts' => isset($enabled['accounts']) ? Account::query()->active()->ordered()->with('institution')->get() : collect(),
            'cardsCount' => $cardsCount,
            'investedTotal' => $investedTotal,
            'hasInvestments' => $hasInvestments,
            'otherAccountsTotal' => isset($enabled['accounts']) ? $this->otherAccountsTotal() : 0,
            'balanceFilter' => isset($enabled['accounts']) ? $this->balanceFilter() : ['options' => [], 'active' => false, 'label' => '', 'count' => 0, 'total' => 0],
            'unread' => $user?->unreadNotifications()->count() ?? 0,
            'cards' => $cards,
            'currentInvoices' => $currentInvoices,
            'invoiceSummaries' => $invoiceSummaries,
            'invoicesTotal' => $invoicesTotal,
            'invoicesMonthLabel' => $invoicesMonthLabel,
            'pending' => $pending,
            'hasTransactions' => Transaction::query()->exists(),
            'balanceChart' => isset($enabled['balance_chart']) ? $this->balanceChart($reports, $summary, $month, $balanceChartMode) : null,
            'incomeExpenseChart' => isset($enabled['income_expense_chart']) ? $this->incomeExpenseChart($summary, $month, $incomeExpenseStyle) : null,
            'monthlyResultChart' => isset($enabled['monthly_result_chart']) ? $this->monthlyResultChart($summary, $month) : null,
            'projectionChart' => isset($enabled['projection_chart']) ? $this->projectionChart($forecast) : null,
            'categoryChart' => isset($enabled['category_chart']) ? $this->categoryDoughnut($budgets->spentByRoot($month)) : null,
            'incomeCategoryChart' => isset($enabled['income_category_chart']) ? $this->incomeCategoryDoughnut($reports, $month) : null,
            'cardsChart' => isset($enabled['cards_chart']) ? $this->cardsChart($reports, $month) : null,
            'budgets' => isset($enabled['budgets']) ? $budgets->forMonth($month)->take(3) : collect(),
            'recent' => $recent,
        ]);
    }

    /** @return list<string> */
    private function validCategoryFilter(mixed $value): array
    {
        $valid = AccountCategory::query()->pluck('id')->map(fn ($id) => (string) $id)->push('0');

        return $valid->intersect(is_array($value) ? array_filter($value, 'is_scalar') : [])->values()->all();
    }

    /**
     * @return array{options: list<array{id: string, name: string, count: int, total: int}>, active: bool, label: string, count: int, total: int}
     */
    private function balanceFilter(): array
    {
        $balances = app(AccountBalanceService::class)->current();
        $byCategory = Account::query()->active()->get(['id', 'account_category_id'])
            ->groupBy(fn (Account $a) => (string) ($a->account_category_id ?? 0));

        $options = AccountCategory::query()->orderBy('name')->get()
            ->map(fn (AccountCategory $c) => ['id' => (string) $c->id, 'name' => $c->name]);

        if ($options->isNotEmpty() && $byCategory->has('0')) {
            $options->push(['id' => '0', 'name' => 'Sem categoria']);
        }

        $options = $options->map(function (array $option) use ($byCategory, $balances) {
            $accounts = $byCategory->get($option['id'], collect());

            return $option + [
                'count' => $accounts->count(),
                'total' => (int) $accounts->sum(fn (Account $a) => $balances[$a->id] ?? 0),
            ];
        })->values();

        $selected = $options->whereIn('id', $this->categoryFilter);

        return [
            'options' => $options->all(),
            'active' => $selected->isNotEmpty(),
            'label' => $selected->count() > 2 ? $selected->count().' categorias' : $selected->pluck('name')->implode(' + '),
            'count' => array_sum($selected->pluck('count')->all()),
            'total' => array_sum($selected->pluck('total')->all()),
        ];
    }

    private function otherAccountsTotal(): int
    {
        $balances = app(AccountBalanceService::class)->current();

        return (int) Account::query()->active()->where('include_in_total', false)->pluck('id')
            ->sum(fn (int $id) => $balances[$id] ?? 0);
    }

    /** @return array<string, mixed> evolução do saldo nos últimos 6 meses (mês atual projetado até o fim do mês) */
    private function balanceChart(ReportService $reports, MonthSummary $summary, CarbonImmutable $month, string $mode): array
    {
        $history = $reports->balanceHistory($month->subMonthsNoOverflow(5), CarbonImmutable::today());
        $months = $history['months'];
        $lastIndex = count($months) - 1;
        $labels = array_map(fn ($m) => ucfirst($m['month']->locale('pt_BR')->translatedFormat('M/y')), $months);

        $totalData = array_column($months, 'balance');
        if ($lastIndex >= 0) {
            $labels[$lastIndex] .= ' (prev.)';
            $totalData[$lastIndex] = $summary->projectedTotal($month);
        }

        $datasets = [[
            'label' => 'Total',
            'data' => $totalData,
            'borderColor' => $mode === 'accounts' ? 'var(--ink)' : 'var(--brand)',
            'backgroundColor' => $mode === 'accounts' ? 'var(--ink)' : 'var(--brand)',
            'borderWidth' => $mode === 'accounts' ? 3 : 2.5,
            'tension' => 0.3,
            'pointRadius' => 3,
        ]];

        if ($mode === 'accounts') {
            $projectedByAccount = app(AccountBalanceService::class)->projected($month->endOfMonth());
            foreach ($history['accounts'] as $account) {
                $accData = array_map(fn ($m) => $m['accounts'][$account['id']] ?? 0, $months);
                if ($lastIndex >= 0) {
                    $accData[$lastIndex] = $projectedByAccount[$account['id']] ?? 0;
                }
                $datasets[] = [
                    'label' => $account['name'],
                    'data' => $accData,
                    'borderColor' => $account['color'],
                    'backgroundColor' => $account['color'],
                    'borderWidth' => 2,
                    'tension' => 0.3,
                    'pointRadius' => 2,
                ];
            }
        }

        return [
            'type' => 'line',
            'legend' => $mode === 'accounts',
            'data' => ['labels' => $labels, 'datasets' => $datasets],
        ];
    }

    /** @return array<string, mixed>|null receitas × despesas dos últimos 6 meses */
    private function incomeExpenseChart(MonthSummary $summary, CarbonImmutable $month, string $style): ?array
    {
        $labels = $income = $expense = [];

        for ($i = 5; $i >= 0; $i--) {
            $m = $month->subMonthsNoOverflow($i);
            $totals = $summary->totals($m);
            $labels[] = ucfirst($m->locale('pt_BR')->translatedFormat('M'));
            $income[] = $totals['income'];
            $expense[] = $totals['expense'];
        }

        if (array_sum($income) + array_sum($expense) === 0) {
            return null;
        }

        if ($style === 'bar') {
            return [
                'type' => 'bar',
                'data' => ['labels' => $labels, 'datasets' => [
                    ['label' => 'Receitas', 'data' => $income, 'backgroundColor' => 'var(--income)', 'borderRadius' => 4],
                    ['label' => 'Despesas', 'data' => $expense, 'backgroundColor' => 'var(--expense)', 'borderRadius' => 4],
                ]],
            ];
        }

        return [
            'type' => 'line',
            'data' => ['labels' => $labels, 'datasets' => [
                ['label' => 'Receitas', 'data' => $income, 'borderColor' => 'var(--income)', 'backgroundColor' => 'var(--income)', 'borderWidth' => 2.5, 'tension' => 0.3, 'pointRadius' => 3],
                ['label' => 'Despesas', 'data' => $expense, 'borderColor' => 'var(--expense)', 'backgroundColor' => 'var(--expense)', 'borderWidth' => 2.5, 'tension' => 0.3, 'pointRadius' => 3],
            ]],
        ];
    }

    /** @return array<string, mixed>|null saldo mensal (receitas - despesas) dos últimos 6 meses */
    private function monthlyResultChart(MonthSummary $summary, CarbonImmutable $month): ?array
    {
        $labels = $values = $colors = [];
        $hasData = false;

        for ($i = 5; $i >= 0; $i--) {
            $m = $month->subMonthsNoOverflow($i);
            $totals = $summary->totals($m);
            $diff = $totals['income'] - $totals['expense'];
            if ($totals['income'] > 0 || $totals['expense'] > 0) {
                $hasData = true;
            }
            $labels[] = ucfirst($m->locale('pt_BR')->translatedFormat('M'));
            $values[] = $diff;
            $colors[] = $diff < 0 ? 'var(--expense)' : 'var(--income)';
        }

        if (! $hasData) {
            return null;
        }

        return [
            'type' => 'bar',
            'legend' => false,
            'data' => ['labels' => $labels, 'datasets' => [[
                'label' => 'Resultado',
                'data' => $values,
                'backgroundColor' => $colors,
                'borderRadius' => 5,
            ]]],
        ];
    }

    /** @return array<string, mixed> projeção de saldo dos próximos 6 meses */
    private function projectionChart(ForecastService $forecast): array
    {
        $months = $forecast->months(6);

        return [
            'type' => 'bar',
            'legend' => false,
            'data' => [
                'labels' => array_map(fn ($m) => ucfirst($m['month']->locale('pt_BR')->translatedFormat('M')), $months),
                'datasets' => [[
                    'label' => 'Saldo no fim do mês',
                    'data' => array_column($months, 'end'),
                    'backgroundColor' => array_map(fn ($m) => $m['end'] < 0 ? 'var(--expense)' : 'var(--brand)', $months),
                    'borderRadius' => 6,
                ]],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $spentByRoot
     * @return array<string, mixed>|null
     */
    private function categoryDoughnut(array $spentByRoot): ?array
    {
        $spent = collect($spentByRoot)->map(fn (array $s) => $s['total'])->filter()->sortDesc();
        if ($spent->isEmpty()) {
            return null;
        }

        $categories = Category::query()->whereIn('id', $spent->keys())->get()->keyBy('id');
        $top = $spent->take(6);
        $others = $spent->slice(6)->sum();

        $labels = $top->keys()->map(fn ($id) => $categories[$id]->name ?? '—')->all();
        $colors = $top->keys()->map(fn ($id) => $categories[$id]->color ?? '#6b7280')->all();
        $values = $top->values()->all();

        if ($others > 0) {
            $labels[] = 'Outras';
            $colors[] = '#9ca3af';
            $values[] = $others;
        }

        return [
            'type' => 'doughnut',
            'data' => ['labels' => $labels, 'datasets' => [['data' => $values, 'backgroundColor' => $colors, 'borderWidth' => 0]]],
            'legendItems' => array_map(null, $labels, $colors, $values),
            'total' => (int) $spent->sum(),
        ];
    }

    /** @return array<string, mixed>|null rosca de receitas do mês por categoria */
    private function incomeCategoryDoughnut(ReportService $reports, CarbonImmutable $month): ?array
    {
        $rows = $reports->byCategory('income', $month->startOfMonth(), $month->endOfMonth());
        if ($rows === []) {
            return null;
        }

        $top = array_slice($rows, 0, 6);
        $rest = array_slice($rows, 6);
        $labels = array_column($top, 'name');
        $colors = array_column($top, 'color');
        $values = array_column($top, 'total');

        $others = (int) array_sum(array_column($rest, 'total'));
        if ($others > 0) {
            $labels[] = 'Outras';
            $colors[] = '#9ca3af';
            $values[] = $others;
        }

        return [
            'type' => 'doughnut',
            'data' => ['labels' => $labels, 'datasets' => [['data' => $values, 'backgroundColor' => $colors, 'borderWidth' => 0]]],
            'legendItems' => array_map(null, $labels, $colors, $values),
            'total' => (int) array_sum(array_column($rows, 'total')),
        ];
    }

    /** @return array<string, mixed>|null faturas por cartão dos últimos 6 meses */
    private function cardsChart(ReportService $reports, CarbonImmutable $month): ?array
    {
        $data = $reports->invoicesByCard($month->subMonthsNoOverflow(5), $month->endOfMonth());
        if ($data['cards'] === []) {
            return null;
        }

        $datasets = array_map(fn (array $card) => [
            'label' => $card['name'],
            'data' => $card['totals'],
            'backgroundColor' => $card['color'],
            'borderRadius' => 4,
        ], $data['cards']);

        return [
            'type' => 'bar',
            'stacked' => true,
            'legend' => true,
            'data' => ['labels' => $data['months'], 'datasets' => $datasets],
        ];
    }

    /** @return array<string, mixed> */
    private function row(Transaction $t): array
    {
        return [
            'kind' => 'transaction',
            'id' => $t->id,
            'date' => $t->date,
            'description' => $t->description,
            'subtitle' => collect([Month::dayLabel($t->date), $t->is_adjustment ? 'Ajuste de saldo' : $t->category?->name, $t->creditCard ? 'Cartão '.$t->creditCard->name : null])->filter()->implode(' · '),
            'amount' => $t->signedAmount(),
            'paid' => $t->isPaid(),
            'overdue' => $t->isOverdue(),
            'icon' => $t->is_adjustment ? 'scale' : ($t->category->icon ?? 'tag'),
            'color' => $t->category->color ?? '#6b7280',
            'type' => $t->type,
        ];
    }
}
