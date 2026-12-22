<div x-data="{
        startX: null,
        summaryExpanded: false,
        searchOpen: {{ $search !== '' ? 'true' : 'false' }},
     }"
     x-on:touchstart.passive="startX = $event.touches[0].clientX"
     x-on:touchend="if (startX !== null) { const dx = $event.changedTouches[0].clientX - startX; if (Math.abs(dx) > 80 && !document.body.style.overflow) { dx > 0 ? $wire.previousMonth() : $wire.nextMonth() } startX = null }">

    <x-ui.app-bar title="Lançamentos" large>
        <x-slot:actions>
            <button type="button" @click="searchOpen = ! searchOpen; if (searchOpen) $nextTick(() => $refs.quickSearch?.focus())"
                    @class(['tap rounded-full p-2 hover:bg-card', 'text-brand' => $search !== '', 'text-muted' => $search === ''])
                    aria-label="Buscar lançamentos">
                @svg('heroicon-o-magnifying-glass', 'size-6')
            </button>
            <button type="button" x-on:click="$dispatch('open-sheet', 'filters')"
                    class="tap relative rounded-full p-2 text-muted hover:bg-card" aria-label="Filtros">
                @svg('heroicon-o-funnel', 'size-6')
                @if ($activeFilters)
                    <span class="absolute right-1 top-1 grid size-4 place-items-center rounded-full bg-brand text-[10px] font-bold text-white">{{ $activeFilters }}</span>
                @endif
            </button>
            <button type="button" x-on:click="$dispatch('open-sheet', 'statement-menu')"
                    class="tap rounded-full p-2 text-muted hover:bg-card" aria-label="Mais opções">
                @svg('heroicon-o-ellipsis-vertical', 'size-6')
            </button>
        </x-slot:actions>
        <x-slot:below>
            <div x-show="searchOpen" x-cloak x-transition.opacity.duration.120ms class="px-4 pb-2">
                <x-ui.input x-ref="quickSearch" name="quick_search" wire:model.live.debounce.400ms="search"
                            placeholder="Buscar pela descrição" type="search" aria-label="Buscar" />
            </div>
            <x-ui.month-switcher :prev="$prevMonthLabel" :label="$currentMonthLabel" :next="$nextMonthLabel" />
        </x-slot:below>
    </x-ui.app-bar>

    <div class="space-y-2 pb-28 pt-2 lg:pb-8">
        @if ($activeFilters)
            <div class="flex items-center justify-between px-4 pb-1 text-xs">
                <span class="text-muted">{{ $activeFilters }} {{ $activeFilters === 1 ? 'filtro ativo' : 'filtros ativos' }}</span>
                <button type="button" wire:click="clearFilters" class="font-semibold text-brand">Limpar filtros</button>
            </div>
        @endif

        <div class="space-y-4" wire:loading.class="opacity-60" wire:target="previousMonth,nextMonth,type,account,category,status,search">
            @forelse ($groups as $day => $rows)
                <section wire:key="day-{{ $day }}">
                    <h2 class="px-4 pb-1 text-xs font-semibold text-muted">
                        {{ \Carbon\CarbonImmutable::parse($day)->locale('pt_BR')->translatedFormat('d \d\e F') }}
                    </h2>
                    <div class="divide-y divide-line/60">
                        @foreach ($rows as $row)
                            <div wire:key="{{ $row['kind'] }}-{{ $row['id'] }}">
                                <x-ui.entry-row :row="$row" variant="minimal" />
                            </div>
                        @endforeach
                    </div>
                </section>
            @empty
                <div class="px-4 pt-4">
                    <x-ui.card>
                        <x-ui.empty-state icon="arrows-right-left" :title="$activeFilters ? 'Nada encontrado' : 'Nenhum lançamento em '.$monthLabel"
                            :description="$activeFilters ? 'Tente ajustar os filtros.' : 'Toque no + para registrar uma despesa, receita ou transferência.'" />
                    </x-ui.card>
                </div>
            @endforelse
        </div>
    </div>

    {{-- Faixa inferior fixa e expansível (estilo Organizze) --}}
    <div class="fixed inset-x-0 bottom-[calc(4rem+env(safe-area-inset-bottom))] z-20 border-t border-line bg-card/95 backdrop-blur lg:sticky lg:bottom-0 lg:mx-0 lg:mt-4 lg:rounded-2xl lg:border lg:shadow-sm">
        <button type="button" @click="summaryExpanded = ! summaryExpanded"
                class="tap block w-full px-4 pb-3 pt-1 text-left"
                :aria-expanded="summaryExpanded"
                aria-label="Expandir ou recolher previsão do mês">
            <span class="mb-1 flex justify-center text-muted">
                @svg('heroicon-m-chevron-up', 'size-4 transition-transform duration-200', ['x-bind:class' => "summaryExpanded && 'rotate-180'"])
            </span>

            <div class="grid grid-cols-3 gap-2 text-center">
                <div class="min-w-0">
                    <x-ui.money :value="$summaryBar['income_paid']" class="block truncate text-sm font-semibold text-income" />
                    <span class="block text-[11px] text-muted">entradas</span>
                </div>
                <div class="min-w-0">
                    <x-ui.money :value="$summaryBar['expense_paid'] > 0 ? -$summaryBar['expense_paid'] : 0" class="block truncate text-sm font-semibold text-expense" />
                    <span class="block text-[11px] text-muted">saídas</span>
                </div>
                <div class="min-w-0">
                    <x-ui.money :value="$summaryBar['real_balance']" @class(['block truncate text-sm font-semibold', 'text-expense' => $summaryBar['real_balance'] < 0, 'text-sky-600 dark:text-sky-400' => $summaryBar['real_balance'] >= 0]) />
                    <span class="block text-[11px] text-muted">saldo</span>
                </div>
            </div>

            <div x-show="summaryExpanded" x-cloak x-transition.opacity.duration.150ms
                 class="mt-3 grid grid-cols-3 gap-2 border-t border-line/70 pt-3 text-center">
                <div class="min-w-0">
                    <x-ui.money :value="$summaryBar['income_expected']" class="block truncate text-sm font-semibold text-income opacity-90" />
                    <span class="block text-[11px] text-muted">previsto</span>
                </div>
                <div class="min-w-0">
                    <x-ui.money :value="$summaryBar['expense_expected'] > 0 ? -$summaryBar['expense_expected'] : 0" class="block truncate text-sm font-semibold text-expense opacity-90" />
                    <span class="block text-[11px] text-muted">previsto</span>
                </div>
                <div class="min-w-0">
                    <x-ui.money :value="$summaryBar['projected_balance']" @class(['block truncate text-sm font-semibold opacity-90', 'text-expense' => $summaryBar['projected_balance'] < 0, 'text-sky-600 dark:text-sky-400' => $summaryBar['projected_balance'] >= 0]) />
                    <span class="block text-[11px] text-muted">previsto</span>
                </div>
            </div>
        </button>
    </div>

    {{-- Menu de opções (⋮) --}}
    <x-ui.bottom-sheet name="statement-menu" title="Opções">
        <div class="divide-y divide-line">
            <button type="button" wire:click="toggleOrder" @click="close()"
                    class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                @svg($order === 'asc' ? 'heroicon-o-bars-arrow-down' : 'heroicon-o-bars-arrow-up', 'size-5 text-muted')
                <span class="flex-1 font-medium">
                    {{ $order === 'asc' ? 'Mostrar mais recentes primeiro' : 'Mostrar do início do mês' }}
                </span>
            </button>

            <button type="button" x-data @click="$store.privacy.toggle(); close()"
                    class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                <span x-show="! $store.privacy.hidden">@svg('heroicon-o-eye-slash', 'size-5 text-muted')</span>
                <span x-show="$store.privacy.hidden" x-cloak>@svg('heroicon-o-eye', 'size-5 text-muted')</span>
                <span class="flex-1 font-medium" x-text="$store.privacy.hidden ? 'Mostrar valores' : 'Ocultar valores'"></span>
            </button>

            @if ($selectedAccount)
                <button type="button" wire:click="openAdjustBalance" @click="close()"
                        class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                    @svg('heroicon-o-arrow-path', 'size-5 text-muted')
                    <span class="flex-1 font-medium">Ajustar saldo ({{ $selectedAccount->name }})</span>
                </button>
            @endif
        </div>
    </x-ui.bottom-sheet>

    {{-- Filtros --}}
    <x-ui.bottom-sheet name="filters" title="Filtros">
        <div class="space-y-4">
            <x-ui.input name="search" wire:model.live.debounce.400ms="search" placeholder="Buscar pela descrição" type="search" aria-label="Buscar" />
            <x-ui.select label="Tipo" name="type" wire:model.live="type" :options="['expense' => 'Despesas', 'income' => 'Receitas', 'transfer' => 'Transferências']" placeholder="Todos" />
            <x-ui.select label="Situação" name="status" wire:model.live="status" :options="['paid' => 'Efetivados', 'pending' => 'Pendentes']" placeholder="Todos" />
            <x-ui.select label="Conta" name="account" wire:model.live="account" :options="$accounts" placeholder="Todas" />
            <div>
                <label for="f-category" class="mb-1.5 block text-sm font-medium">Categoria</label>
                <div class="relative">
                    <select id="f-category" wire:model.live="category" class="block w-full appearance-none rounded-xl border border-line bg-card py-3 pl-4 pr-10 outline-none focus:border-brand">
                        <option value="">Todas</option>
                        @foreach ($categories->groupBy('type') as $catType => $roots)
                            <optgroup label="{{ \App\Models\Category::TYPES[$catType] }}">
                                @foreach ($roots as $root)
                                    <option value="{{ $root->id }}">{{ $root->name }}</option>
                                    @foreach ($root->children as $child)
                                        <option value="{{ $child->id }}">&nbsp;&nbsp;↳ {{ $child->name }}</option>
                                    @endforeach
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    @svg('heroicon-m-chevron-up-down', 'pointer-events-none absolute right-3 top-1/2 size-5 -translate-y-1/2 text-muted')
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3 pt-1">
                <x-ui.button type="button" variant="secondary" wire:click="clearFilters">Limpar</x-ui.button>
                <x-ui.button type="button" x-on:click="close()">Ver resultados</x-ui.button>
            </div>
        </div>
    </x-ui.bottom-sheet>

    {{-- Ajuste rápido de saldo --}}
    @if ($selectedAccount)
        <x-ui.bottom-sheet name="adjust-balance" title="Ajustar saldo">
            <form wire:submit="adjustBalance" class="space-y-4">
                <div class="rounded-xl bg-canvas px-4 py-3 text-sm">
                    <p class="font-medium">{{ $selectedAccount->name }}</p>
                    <p class="text-muted">Saldo no app: {{ \App\Support\Money::format($selectedAccount->balance()) }}</p>
                </div>
                <x-ui.money-input label="Saldo real no banco" name="real_balance" wire:model="real_balance" allow-negative
                    hint="Criaremos um lançamento de ajuste com a diferença." />
                <x-ui.button class="w-full">Ajustar</x-ui.button>
            </form>
        </x-ui.bottom-sheet>
    @endif
</div>
