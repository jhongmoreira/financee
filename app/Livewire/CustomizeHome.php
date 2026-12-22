<?php

namespace App\Livewire;

use App\Support\HomeCards;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Customizar tela inicial')]
class CustomizeHome extends Component
{
    /** @var list<array{key: string, enabled: bool}> */
    public array $items = [];

    /** "total" (apenas linha Total) ou "accounts" (Total + linhas por conta). */
    public string $balanceChartMode = 'total';

    /** "line" (linhas) ou "bar" (barras). */
    public string $incomeExpenseStyle = 'line';

    public function mount(): void
    {
        $user = Auth::user();
        $this->items = HomeCards::resolve($user?->setting('home_cards'));
        $this->balanceChartMode = $user?->setting('home_balance_chart_mode') === 'accounts' ? 'accounts' : 'total';
        $this->incomeExpenseStyle = $user?->setting('home_income_expense_style') === 'bar' ? 'bar' : 'line';
    }

    public function toggle(string $key): void
    {
        foreach ($this->items as $index => $item) {
            if ($item['key'] === $key) {
                $this->items[$index]['enabled'] = ! $item['enabled'];
                $this->persist();

                return;
            }
        }
    }

    public function moveUp(string $key): void
    {
        $index = $this->indexOf($key);
        if ($index === null || $index === 0) {
            return;
        }

        [$this->items[$index - 1], $this->items[$index]] = [$this->items[$index], $this->items[$index - 1]];
        $this->persist();
    }

    public function moveDown(string $key): void
    {
        $index = $this->indexOf($key);
        if ($index === null || $index >= count($this->items) - 1) {
            return;
        }

        [$this->items[$index + 1], $this->items[$index]] = [$this->items[$index], $this->items[$index + 1]];
        $this->persist();
    }

    public function setBalanceChartMode(string $mode): void
    {
        $this->balanceChartMode = $mode === 'accounts' ? 'accounts' : 'total';
        Auth::user()?->updateSetting('home_balance_chart_mode', $this->balanceChartMode);
    }

    public function setIncomeExpenseStyle(string $style): void
    {
        $this->incomeExpenseStyle = $style === 'bar' ? 'bar' : 'line';
        Auth::user()?->updateSetting('home_income_expense_style', $this->incomeExpenseStyle);
    }

    public function resetDefaults(): void
    {
        $this->items = HomeCards::defaults();
        $this->balanceChartMode = 'total';
        $this->incomeExpenseStyle = 'line';
        Auth::user()?->updateSetting('home_cards', null);
        Auth::user()?->updateSetting('home_balance_chart_mode', 'total');
        Auth::user()?->updateSetting('home_income_expense_style', 'line');
        $this->dispatch('toast', message: 'Tela inicial restaurada para o padrão.');
    }

    public function render(): View
    {
        return view('livewire.customize-home', [
            'definitions' => HomeCards::DEFINITIONS,
        ]);
    }

    private function persist(): void
    {
        Auth::user()?->updateSetting('home_cards', $this->items);
    }

    private function indexOf(string $key): ?int
    {
        foreach ($this->items as $index => $item) {
            if ($item['key'] === $key) {
                return $index;
            }
        }

        return null;
    }
}
