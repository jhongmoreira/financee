<?php

namespace App\Livewire\Accounts;

use App\Models\Account;
use App\Models\AccountCategory;
use App\Models\Institution;
use App\Models\Transaction;
use App\Support\Reorder;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @property-read Collection<int, Account> $accounts
 * @property-read int $total
 */
#[Title('Contas')]
class Index extends Component
{
    public bool $showArchived = false;

    public bool $reordering = false;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $adjustingId = null;

    public string $name = '';

    public string $type = 'checking';

    public ?string $institution_id = null;

    public ?string $account_category_id = null;

    public int $initial_balance = 0;

    public string $color = '#059669';

    public bool $include_in_total = true;

    public function move(int $id, int $direction): void
    {
        Reorder::move(Account::query()->active()->ordered(), $id, $direction);
        unset($this->accounts);
    }

    public function create(): void
    {
        $this->resetForm();
        $this->dispatch('open-sheet', 'account-form');
    }

    public function edit(int $id): void
    {
        $account = Account::findOrFail($id);

        $this->resetValidation();
        $this->editingId = $account->id;
        $this->name = $account->name;
        $this->type = $account->type;
        $this->institution_id = $account->institution_id ? (string) $account->institution_id : null;
        $this->account_category_id = $account->account_category_id ? (string) $account->account_category_id : null;
        $this->initial_balance = $account->initial_balance;
        $this->color = $account->color;
        $this->include_in_total = $account->include_in_total;
        $this->real_balance = $account->balance();

        $this->dispatch('open-sheet', 'account-form');
    }

    /** Ao escolher a instituição, sugere nome e cor (se o usuário ainda não definiu). */
    public function updatedInstitutionId(?string $value): void
    {
        $institution = $value ? Institution::find($value) : null;

        if ($institution && $institution->type !== 'other') {
            if ($this->name === '') {
                $this->name = $institution->name;
            }
            $this->color = $institution->color;
        }
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => ['required', 'string', 'max:60'],
            'type' => ['required', Rule::in(array_keys(Account::TYPES))],
            'institution_id' => ['nullable', 'integer', 'exists:institutions,id'],
            'account_category_id' => ['nullable', 'integer', Rule::exists('account_categories', 'id')->where('user_id', Auth::id())],
            'initial_balance' => ['required', 'integer', 'between:-100000000000,100000000000'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'include_in_total' => ['boolean'],
        ]);

        // O select envia '' quando nada é escolhido
        $data['institution_id'] = $data['institution_id'] ?: null;
        $data['account_category_id'] = $data['account_category_id'] ?: null;

        if ($this->editingId) {
            Account::findOrFail($this->editingId)->update($data);
            $message = 'Conta atualizada.';
        } else {
            Account::create($data);
            $message = 'Conta criada.';
        }

        $this->dispatch('close-sheet', 'account-form');
        $this->dispatch('toast', message: $message);
        $this->resetForm();
    }

    public function toggleArchive(): void
    {
        $account = Account::findOrFail($this->editingId);
        $account->update(['archived_at' => $account->archived_at ? null : now()]);

        $this->dispatch('close-sheet', 'account-form');
        $this->dispatch('toast', message: $account->archived_at ? 'Conta arquivada.' : 'Conta reativada.');
        $this->resetForm();
    }

    public int $real_balance = 0;

    /** Abre o modal rápido de ajuste de saldo (lápis no card da conta). */
    public function openQuickAdjust(int $id): void
    {
        $account = Account::findOrFail($id);

        $this->resetValidation('real_balance');
        $this->adjustingId = $account->id;
        $this->real_balance = $account->balance();

        $this->dispatch('open-sheet', 'quick-adjust-balance');
    }

    /** Cria um lançamento de ajuste para o saldo do app bater com o do banco. */
    public function adjustBalance(): void
    {
        $account = Account::findOrFail($this->adjustingId ?? $this->editingId);
        $this->validate(['real_balance' => ['required', 'integer', 'between:-100000000000,100000000000']]);

        $difference = $this->real_balance - $account->balance();

        if ($difference !== 0) {
            Transaction::create([
                'type' => $difference > 0 ? 'income' : 'expense',
                'description' => 'Ajuste de saldo',
                'amount' => abs($difference),
                'date' => today(),
                'paid_at' => today(),
                'account_id' => $account->id,
                'is_adjustment' => true,
            ]);
        }

        $this->dispatch('close-sheet', 'account-form');
        $this->dispatch('close-sheet', 'quick-adjust-balance');
        $this->dispatch('toast', message: $difference === 0 ? 'O saldo já estava correto.' : 'Saldo ajustado.');
        $this->resetForm();
    }

    public function delete(): void
    {
        $account = Account::findOrFail($this->editingId);

        if ($account->hasMovements()) {
            $this->dispatch('toast', message: 'Esta conta tem lançamentos. Arquive-a em vez de excluir.', type: 'error');

            return;
        }

        $account->delete();

        $this->dispatch('close-sheet', 'account-form');
        $this->dispatch('toast', message: 'Conta excluída.');
        $this->resetForm();
    }

    // ---- Categorias de contas (ex.: "Reserva de emergência") ----

    public string $categoryName = '';

    #[Locked]
    public ?int $categoryEditingId = null;

    public function editCategory(int $id): void
    {
        $category = AccountCategory::findOrFail($id);

        $this->resetValidation('categoryName');
        $this->categoryEditingId = $category->id;
        $this->categoryName = $category->name;
    }

    public function cancelCategoryEdit(): void
    {
        $this->resetValidation('categoryName');
        $this->reset('categoryEditingId', 'categoryName');
    }

    public function saveCategory(): void
    {
        $this->categoryName = trim($this->categoryName);

        $this->validate([
            'categoryName' => [
                'required', 'string', 'max:40',
                Rule::unique('account_categories', 'name')->where('user_id', Auth::id())->ignore($this->categoryEditingId),
            ],
        ], ['categoryName.unique' => 'Já existe uma categoria com esse nome.'], ['categoryName' => 'nome']);

        if ($this->categoryEditingId) {
            AccountCategory::findOrFail($this->categoryEditingId)->update(['name' => $this->categoryName]);
            $message = 'Categoria atualizada.';
        } else {
            AccountCategory::create(['name' => $this->categoryName]);
            $message = 'Categoria criada.';
        }

        $this->dispatch('toast', message: $message);
        $this->cancelCategoryEdit();
        unset($this->accounts);
    }

    /** As contas da categoria continuam existindo, só ficam sem categoria. */
    public function deleteCategory(int $id): void
    {
        $category = AccountCategory::findOrFail($id);
        $category->accounts()->update(['account_category_id' => null]);
        $category->delete();

        if ($this->categoryEditingId === $id) {
            $this->cancelCategoryEdit();
        }
        if ($this->account_category_id === (string) $id) {
            $this->account_category_id = null;
        }

        $this->dispatch('toast', message: 'Categoria excluída.');
        unset($this->accounts);
    }

    /** @return Collection<int, Account> */
    #[Computed]
    public function accounts(): Collection
    {
        return Account::query()->with(['institution', 'category'])
            ->when(! $this->showArchived, fn ($q) => $q->active())
            ->ordered()->get();
    }

    #[Computed]
    public function total(): int
    {
        return $this->accounts->filter(fn (Account $a) => $a->include_in_total && ! $a->archived_at)->sum(fn (Account $a) => $a->balance());
    }

    public function render(): View
    {
        return view('livewire.accounts.index', [
            'institutions' => Institution::options('bank'),
            'accountCategories' => AccountCategory::query()->withCount('accounts')->orderBy('name')->get(),
            'editing' => $this->editingId ? Account::find($this->editingId) : null,
            'adjusting' => $this->adjustingId ? Account::find($this->adjustingId) : null,
        ]);
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->reset('editingId', 'adjustingId', 'name', 'type', 'institution_id', 'account_category_id', 'initial_balance', 'color', 'include_in_total', 'real_balance');
    }
}
