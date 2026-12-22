<div>
    <x-ui.app-bar title="Planejamento" large>
        <x-slot:actions><x-ui.privacy-toggle /></x-slot:actions>
        <x-slot:below>
            <x-ui.month-switcher :label="$monthLabel" />
        </x-slot:below>
    </x-ui.app-bar>

    <div class="space-y-4 px-4 pt-1" wire:loading.class="opacity-60" wire:target="previousMonth,nextMonth">
        @if ($rows->isNotEmpty())
            <x-ui.card class="p-4">
                <div class="flex items-end justify-between gap-3">
                    <div>
                        <p class="text-xs text-muted">Gasto no mês</p>
                        <x-ui.money :value="$totals['spent']" class="block text-2xl font-bold" />
                        <p class="text-xs text-muted">de <x-ui.money :value="$totals['budget']" /> orçados</p>
                    </div>
                    <div class="text-right">
                        <p class="text-xs text-muted">{{ $totals['remaining'] >= 0 ? 'Disponível' : 'Acima do orçamento' }}</p>
                        <x-ui.money :value="abs($totals['remaining'])" @class(['block text-lg font-semibold', 'text-income' => $totals['remaining'] >= 0, 'text-expense' => $totals['remaining'] < 0]) />
                        @if ($totals['per_day'] > 0)
                            <p class="text-xs text-muted"><x-ui.money :value="$totals['per_day']" /> por dia</p>
                        @endif
                    </div>
                </div>
                <x-ui.progress :pct="$totals['pct']" class="mt-3" />
            </x-ui.card>

            <x-ui.card class="divide-y divide-line overflow-hidden">
                @foreach ($rows as $row)
                    <button type="button" wire:key="bud-{{ $row['category']->id }}" wire:click="editBudget({{ $row['category']->id }})" class="tap block w-full px-4 py-3 text-left hover:bg-card-hover">
                        <span class="flex items-center gap-3">
                            <x-ui.badge-avatar :color="$row['category']->color" :icon="$row['category']->icon" class="size-9" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ $row['category']->name }}</span>
                                <span class="block text-xs text-muted"><x-ui.money :value="$row['spent']" /> de <x-ui.money :value="$row['budget']" />{{ $row['is_default'] ? '' : ' · só este mês' }}</span>
                            </span>
                            <span @class(['text-sm font-semibold', 'text-expense' => $row['pct'] > 100, 'text-amber-600 dark:text-amber-400' => $row['pct'] >= 80 && $row['pct'] <= 100, 'text-income' => $row['pct'] < 80])>{{ $row['pct'] }}%</span>
                        </span>
                        <x-ui.progress :pct="$row['pct']" class="mt-2" />
                    </button>
                @endforeach
            </x-ui.card>
        @else
            <x-ui.card>
                <x-ui.empty-state icon="chart-pie" title="Nenhum orçamento em {{ mb_strtolower($monthLabel) }}"
                    description="Defina quanto quer gastar por categoria e acompanhe ao longo do mês. Sugerimos valores pela média dos últimos 3 meses." />
            </x-ui.card>
        @endif

        <div class="grid grid-cols-2 gap-3">
            <x-ui.button type="button" wire:click="editBudget">@svg('heroicon-o-plus', 'size-5') Orçamento</x-ui.button>
            <x-ui.button type="button" variant="secondary" wire:click="copyPrevious">Copiar mês anterior</x-ui.button>
        </div>
    </div>

    <x-ui.bottom-sheet name="budget-form" title="Orçamento da categoria">
        <form wire:submit="saveBudget" class="space-y-4">
            <x-ui.select label="Categoria" name="budget_category_id" wire:model.live="budget_category_id"
                :options="$categoryOptions" placeholder="Selecione" />
            <x-ui.money-input label="Limite mensal" name="budget_amount" wire:model="budget_amount"
                hint="Inclui as subcategorias, despesas em conta e no cartão." />
            <div class="grid grid-cols-2 gap-1 rounded-xl bg-canvas p-1 text-xs font-semibold">
                @foreach (['all' => 'Todos os meses', 'month' => 'Só '.mb_strtolower($monthLabel)] as $value => $label)
                    <label wire:key="bscope-{{ $value }}" @class(['tap cursor-pointer rounded-lg py-2 text-center', 'bg-card text-ink shadow-sm' => $budget_scope === $value, 'text-muted' => $budget_scope !== $value])>
                        <input type="radio" wire:model.live="budget_scope" value="{{ $value }}" class="sr-only"> {{ $label }}
                    </label>
                @endforeach
            </div>
            <x-ui.button class="w-full">Salvar</x-ui.button>
            @if ($budget_category_id && in_array((int) $budget_category_id, $budgetedIds, true))
                <x-ui.button type="button" variant="secondary" class="w-full !text-rose-600 dark:!text-rose-400" wire:click="removeBudget" wire:confirm="Remover o orçamento desta categoria?">Remover orçamento</x-ui.button>
            @endif
        </form>
    </x-ui.bottom-sheet>
</div>
