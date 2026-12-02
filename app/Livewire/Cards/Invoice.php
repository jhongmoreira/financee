<?php

namespace App\Livewire\Cards;

use App\Models\Account;
use App\Models\Category;
use App\Models\CreditCard;
use App\Models\InvoicePayment;
use App\Models\Transaction;
use App\Services\InvoiceService;
use App\Support\Month;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

class Invoice extends Component
{
    #[Locked]
    public int $cardId;

    #[Url(as: 'mes', except: '')]
    public string $month = '';

    #[Url(as: 'tipo', except: '')]
    public string $type = ''; // '' | expense (compras) | income (estornos/créditos)

    #[Url(as: 'categoria', except: '')]
    public string $category = '';

    #[Url(as: 'parcela', except: '')]
    public string $installment = ''; // '' | single (à vista) | installment (parceladas)

    #[Url(as: 'busca', except: '')]
    public string $search = '';

    /** Ordem da lista: desc (mais recentes primeiro — padrão) | asc. Salva nas preferências do usuário. */
    public string $order = 'desc';

    // Pagamento
    public int $pay_amount = 0;

    public ?string $pay_account_id = null;

    public string $pay_date = '';

    public bool $carry_remainder = true;

    public function mount(CreditCard $card, InvoiceService $invoices): void
    {
        $this->cardId = $card->id;
        $this->order = Auth::user()?->setting('invoice_order') === 'asc' ? 'asc' : 'desc';

        if (! preg_match('/^\d{4}-\d{2}$/', $this->month)) {
            $this->month = $invoices->currentInvoice($card)->reference_month;
        }
    }

    public function previousMonth(): void
    {
        $this->month = Month::key(Month::parse($this->month)->subMonth());
    }

    public function nextMonth(): void
    {
        $this->month = Month::key(Month::parse($this->month)->addMonth());
    }

    public function toggleOrder(): void
    {
        $this->order = $this->order === 'asc' ? 'desc' : 'asc';
        Auth::user()?->updateSetting('invoice_order', $this->order);
    }

    public function clearFilters(): void
    {
        $this->reset('type', 'category', 'installment', 'search');
    }

    #[On('entry-saved')]
    public function refresh(): void {}

    public function startPayment(InvoiceService $invoices): void
    {
        $card = $this->card();
        $summary = $invoices->summary($invoices->byReference($card, $this->month));

        $this->resetValidation();
        $this->pay_amount = max(0, $summary['remaining']);
        $this->pay_account_id = (string) ($card->payment_account_id ?? Account::query()->active()->ordered()->value('id') ?? '') ?: null;
        $this->pay_date = today()->toDateString();
        // Em fatura ainda aberta, pagar menos é adiantamento: o restante fica nela.
        $this->carry_remainder = ! in_array($summary['status'], ['open', 'future'], true);

        $this->dispatch('open-sheet', 'pay-invoice');
    }

    public function pay(InvoiceService $invoices): void
    {
        $this->validate([
            'pay_amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'pay_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('user_id', Auth::id())],
            'pay_date' => ['required', 'date_format:Y-m-d'],
        ], attributes: ['pay_amount' => 'valor', 'pay_account_id' => 'conta', 'pay_date' => 'data']);

        $invoice = $invoices->byReference($this->card(), $this->month);
        $invoices->pay($invoice, Account::findOrFail($this->pay_account_id), $this->pay_amount, CarbonImmutable::parse($this->pay_date), $this->carry_remainder);

        $this->dispatch('close-sheet', 'pay-invoice');
        $this->dispatch('entry-saved');
        $this->dispatch('toast', message: 'Pagamento registrado.');
    }

    public function undoPayment(int $paymentId, InvoiceService $invoices): void
    {
        $invoices->undoPayment(InvoicePayment::findOrFail($paymentId));
        $this->dispatch('entry-saved');
        $this->dispatch('toast', message: 'Pagamento desfeito.');
    }

    public function render(InvoiceService $invoices): View
    {
        $card = $this->card();
        $invoice = $invoices->byReference($card, $this->month);
        $summary = $invoices->summary($invoice);

        $search = trim($this->search);
        $categoryIds = $this->categoryIds();

        $rows = Transaction::query()->where('invoice_id', $invoice->id)->with('category')
            ->when(in_array($this->type, ['income', 'expense'], true), fn ($q) => $q->where('type', $this->type))
            ->when($categoryIds, fn ($q) => $q->whereIn('category_id', $categoryIds))
            ->when($this->installment === 'single', fn ($q) => $q->whereNull('installment_plan_id'))
            ->when($this->installment === 'installment', fn ($q) => $q->whereNotNull('installment_plan_id'))
            ->when($search !== '', fn ($q) => $q->where('description', 'like', '%'.$search.'%'))
            ->orderBy('date', $this->order)->orderBy('id', $this->order)->get()
            ->map(fn (Transaction $t) => [
                'kind' => 'transaction',
                'id' => $t->id,
                'date' => $t->date,
                'day' => $t->date->toDateString(),
                'description' => $t->description.($t->installmentLabel() ? ' ('.$t->installmentLabel().')' : ''),
                'subtitle' => $t->category->name ?? ($t->type === 'income' ? 'Estorno / crédito' : 'Sem categoria'),
                'amount' => $t->signedAmount(),
                'paid' => true,
                'overdue' => false,
                'icon' => $t->category->icon ?? ($t->type === 'income' ? 'arrow-uturn-left' : 'credit-card'),
                'color' => $t->category->color ?? '#7c3aed',
                'type' => $t->type,
            ]);

        $activeFilters = collect([$this->type, $this->category, $this->installment, $this->search])->filter()->count();

        return view('livewire.cards.invoice', [
            'card' => $card,
            'invoice' => $invoice,
            'summary' => $summary,
            'groups' => $rows->groupBy('day'),
            'payments' => $invoice->payments()->with('account')->get(),
            'accounts' => Account::query()->active()->ordered()->pluck('name', 'id')->all(),
            'used' => $card->usedLimit(),
            'activeFilters' => $activeFilters,
            'filteredTotal' => (int) $rows->sum('amount'),
            'filteredCount' => $rows->count(),
            'categories' => Category::query()->roots()->with('children')->orderBy('type')->orderBy('sort_order')->get(),
        ])->title($card->name.' · Fatura');
    }

    /** @return list<int> categoria escolhida + subcategorias */
    private function categoryIds(): array
    {
        if ($this->category === '') {
            return [];
        }

        $id = (int) $this->category;

        return Category::query()->where('id', $id)->orWhere('parent_id', $id)->pluck('id')->all();
    }

    private function card(): CreditCard
    {
        return CreditCard::findOrFail($this->cardId);
    }
}
