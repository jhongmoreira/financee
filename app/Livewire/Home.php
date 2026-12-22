<?php

namespace App\Livewire;

use App\Models\Account;
use App\Models\AccountCategory;
use App\Models\CreditCard;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Services\AccountBalanceService;
use App\Services\InvestmentService;
use App\Services\InvoiceService;
use App\Services\MonthSummary;
use App\Services\ReportService;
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

    public function render(MonthSummary $summary, InvoiceService $invoices, InvestmentService $investments, ReportService $reports): View
    {
        $month = CarbonImmutable::today()->startOfMonth();

        $cards = CreditCard::query()->active()->ordered()->get();
        $currentInvoices = $cards->mapWithKeys(fn (CreditCard $c) => [$c->id => $invoices->currentInvoice($c)]);
        $invoiceSummaries = $invoices->summaries($currentInvoices->values());
        $invoicesTotal = (int) collect($invoiceSummaries)->sum('total');
        $firstInvoice = $currentInvoices->first();
        $invoicesMonthLabel = $firstInvoice
            ? ucfirst($firstInvoice->due_date->locale('pt_BR')->translatedFormat('F'))
            : ucfirst($month->locale('pt_BR')->translatedFormat('F'));

        // Faturas fechadas com saldo a pagar que vencem em até 7 dias (ou já venceram)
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

        // Pendências: vencidas + próximos 7 dias
        $pending = Transaction::query()->with(['category', 'account', 'creditCard'])->whereNull('paid_at')->whereNull('credit_card_id')
            ->where('date', '<=', today()->addDays(7)->toDateString())
            ->orderBy('date')->limit(6)->get();

        return view('livewire.home', [
            'monthLabel' => Month::label($month),
            'total' => $summary->currentTotal(),
            'projected' => $summary->projectedTotal($month),
            'accounts' => Account::query()->active()->ordered()->with('institution')->get(),
            'cardsCount' => $cards->count(),
            'investedTotal' => $investments->totalValue(),
            'otherAccountsTotal' => $this->otherAccountsTotal(),
            'balanceFilter' => $this->balanceFilter(),
            'unread' => auth()->user()?->unreadNotifications()->count() ?? 0,
            'balanceChart' => $this->balanceChart($reports, $month),
            'cards' => $cards,
            'currentInvoices' => $currentInvoices,
            'invoiceSummaries' => $invoiceSummaries,
            'invoicesTotal' => $invoicesTotal,
            'invoicesMonthLabel' => $invoicesMonthLabel,
            'hasTransactions' => Transaction::query()->exists(),
            'pending' => $invoiceRows->values()->concat($pending->map(fn (Transaction $t) => $this->row($t)))->sortBy(fn ($r) => $r['date']->toDateString())->values(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function validCategoryFilter(mixed $value): array
    {
        $valid = AccountCategory::query()->pluck('id')->map(fn ($id) => (string) $id)->push('0');

        return $valid->intersect(is_array($value) ? array_filter($value, 'is_scalar') : [])->values()->all();
    }

    /**
     * Opções do filtro (categoria + saldo das contas ativas dela) e, com filtro ativo,
     * a soma das contas das categorias marcadas — inclusive as que ficam fora do saldo geral.
     *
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

    /** Saldo atual das contas ativas que NÃO entram no saldo geral. */
    private function otherAccountsTotal(): int
    {
        $balances = app(AccountBalanceService::class)->current();

        return (int) Account::query()->active()->where('include_in_total', false)->pluck('id')
            ->sum(fn (int $id) => $balances[$id] ?? 0);
    }

    /** @return array<string, mixed> evolução do saldo efetivado nos últimos 6 meses (total e por conta) */
    private function balanceChart(ReportService $reports, CarbonImmutable $month): array
    {
        $history = $reports->balanceHistory($month->subMonthsNoOverflow(5), CarbonImmutable::today());
        $months = $history['months'];
        $labels = array_map(fn ($m) => ucfirst($m['month']->locale('pt_BR')->translatedFormat('M/y')), $months);

        $datasets = [[
            'label' => 'Total',
            'data' => array_column($months, 'balance'),
            'borderColor' => 'var(--ink)',
            'backgroundColor' => 'var(--ink)',
            'borderWidth' => 3,
            'tension' => 0.3,
            'pointRadius' => 3,
        ]];

        foreach ($history['accounts'] as $account) {
            $datasets[] = [
                'label' => $account['name'],
                'data' => array_map(fn ($m) => $m['accounts'][$account['id']] ?? 0, $months),
                'borderColor' => $account['color'],
                'backgroundColor' => $account['color'],
                'borderWidth' => 2,
                'tension' => 0.3,
                'pointRadius' => 2,
            ];
        }

        return [
            'type' => 'line',
            'legend' => true,
            'data' => ['labels' => $labels, 'datasets' => $datasets],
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
