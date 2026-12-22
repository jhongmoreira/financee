<div>
    <x-ui.app-bar>
        <x-slot:leading>
            <a href="{{ route('profile') }}" wire:navigate class="flex items-center gap-3">
                <x-ui.avatar :user="auth()->user()" class="size-9 text-sm" />
                <span class="leading-tight">
                    <span class="block text-xs text-muted">{{ now()->hour < 12 ? 'Bom dia' : (now()->hour < 18 ? 'Boa tarde' : 'Boa noite') }},</span>
                    <span class="block font-semibold">{{ auth()->user()->firstName() }}</span>
                </span>
            </a>
        </x-slot:leading>
        <x-slot:actions>
            <x-ui.privacy-toggle />
            <a href="{{ route('notifications') }}" wire:navigate class="tap relative rounded-full p-2 text-muted hover:bg-card" aria-label="Notificações">
                @svg('heroicon-o-bell', 'size-6')
                @if ($unread)
                    <span class="absolute right-1 top-1 grid min-w-4 place-items-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white">{{ $unread > 9 ? '9+' : $unread }}</span>
                @endif
            </a>
        </x-slot:actions>
    </x-ui.app-bar>

    <div class="space-y-4 px-4 pb-6 pt-2">
        @foreach ($cardsLayout as $cardKey)
            @switch($cardKey)
                @case('accounts')
                    {{-- Saldo geral / Patrimônio total + Minhas contas --}}
                    <x-ui.card wire:key="home-block-accounts" class="p-4">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                @if ($balanceFilter['active'])
                                    <p class="truncate text-xs text-muted">{{ $balanceFilter['label'] }}</p>
                                @else
                                    <button type="button" wire:click="toggleBalanceView"
                                            class="tap -mx-1 flex items-center gap-1.5 rounded-lg px-1 text-xs font-medium text-muted hover:text-ink"
                                            aria-label="{{ $balanceView === 'geral' ? 'Mostrar patrimônio total' : 'Mostrar saldo geral' }}">
                                        {{ $balanceView === 'geral' ? 'Saldo geral' : 'Patrimônio total' }}
                                        @svg('heroicon-m-arrows-right-left', 'size-3.5')
                                    </button>
                                @endif

                                @if ($balanceFilter['active'])
                                    <x-ui.money :value="$balanceFilter['total']" @class(['mt-0.5 block text-2xl font-bold tracking-tight', 'text-expense' => $balanceFilter['total'] < 0]) />
                                    <p class="mt-1 text-xs text-muted">
                                        Soma de {{ $balanceFilter['count'] }} {{ $balanceFilter['count'] === 1 ? 'conta' : 'contas' }} ·
                                        <button type="button" wire:click="clearCategoryFilter" class="font-semibold text-brand underline underline-offset-2">Limpar filtro</button>
                                    </p>
                                @elseif ($balanceView === 'geral')
                                    <x-ui.money :value="$total" @class(['mt-0.5 block text-2xl font-bold tracking-tight', 'text-expense' => $total < 0]) />
                                    <p class="mt-1 text-xs text-muted">Previsto para o fim de {{ mb_strtolower($monthLabel) }}: <x-ui.money :value="$projected" class="font-semibold text-ink" /></p>
                                @else
                                    <x-ui.money :value="$total + $otherAccountsTotal + $investedTotal" class="mt-0.5 block text-2xl font-bold tracking-tight" />
                                    <div class="mt-2 space-y-0.5 text-xs text-muted">
                                        <div class="flex justify-between gap-3"><span>Contas no saldo geral</span><x-ui.money :value="$total" class="font-semibold text-ink" /></div>
                                        @if ($otherAccountsTotal !== 0)
                                            <div class="flex justify-between gap-3"><span>Outras contas</span><x-ui.money :value="$otherAccountsTotal" class="font-semibold text-ink" /></div>
                                        @endif
                                        <div class="flex justify-between gap-3"><span>Investimentos</span><x-ui.money :value="$investedTotal" class="font-semibold text-ink" /></div>
                                    </div>
                                @endif
                            </div>

                            <button type="button" x-data @click="$dispatch('open-sheet', 'balance-filter')"
                                    @class([
                                        'tap -mr-1 -mt-1 shrink-0 rounded-full p-2 hover:bg-canvas',
                                        'bg-brand/15 text-brand' => $balanceFilter['active'],
                                        'text-muted' => ! $balanceFilter['active'],
                                    ])
                                    aria-label="Filtrar saldo por categoria de conta{{ $balanceFilter['active'] ? ' (filtro ativo)' : '' }}">
                                @svg($balanceFilter['active'] ? 'heroicon-s-funnel' : 'heroicon-o-funnel', 'size-5')
                            </button>
                        </div>

                        <hr class="my-4 border-line">

                        <h2 class="mb-2 text-sm font-semibold">Minhas contas</h2>

                        <div class="divide-y divide-line">
                            @foreach ($accounts as $account)
                                @php
                                    $accBalance = $account->balance();
                                @endphp
                                <a href="{{ route('transactions', ['conta' => $account->id]) }}" wire:navigate wire:key="home-acc-{{ $account->id }}"
                                   class="tap -mx-2 flex items-center gap-3 rounded-xl px-2 py-2.5 hover:bg-card-hover">
                                    @if ($account->institution && $account->institution->type !== 'other')
                                        <x-ui.badge-avatar :color="$account->color" :text="$account->institution->short" class="size-9" />
                                    @else
                                        <x-ui.badge-avatar :color="$account->color" :icon="$account->typeIcon()" class="size-9" />
                                    @endif
                                    <span class="min-w-0 flex-1 leading-tight">
                                        <span class="block truncate font-medium">{{ $account->name }}</span>
                                        <span class="block truncate text-xs text-muted">{{ \App\Models\Account::TYPES[$account->type][0] ?? 'Conta' }}</span>
                                    </span>
                                    <x-ui.money :value="$accBalance" @class(['shrink-0 text-sm font-semibold', 'text-expense' => $accBalance < 0, 'text-sky-600 dark:text-sky-400' => $accBalance >= 0]) />
                                </a>
                            @endforeach
                        </div>

                        <a href="{{ route('accounts') }}" wire:navigate
                           class="tap mt-3 block w-full rounded-xl border border-brand px-4 py-2.5 text-center text-sm font-semibold text-brand hover:bg-brand/10">
                            Gerenciar contas
                        </a>
                    </x-ui.card>
                    @break

                @case('cards')
                    @if ($cards->isNotEmpty())
                        <x-ui.card wire:key="home-block-cards" class="p-4">
                            <div>
                                <p class="text-xs font-medium text-muted">Faturas de {{ mb_strtolower($invoicesMonthLabel) }}</p>
                                <x-ui.money :value="$invoicesTotal > 0 ? -$invoicesTotal : 0" @class(['mt-0.5 block text-2xl font-bold tracking-tight', 'text-expense' => $invoicesTotal > 0]) />
                            </div>

                            <hr class="my-4 border-line">

                            <h2 class="mb-3 text-sm font-semibold">Meus cartões</h2>

                            <div class="space-y-4">
                                @foreach ($cards as $card)
                                    @php
                                        $inv = $currentInvoices[$card->id];
                                        $invTotal = $invoiceSummaries[$inv->id]['total'];
                                        $available = $card->availableLimit();
                                    @endphp
                                    <a href="{{ route('cards.invoice', $card) }}" wire:navigate wire:key="home-card-{{ $card->id }}"
                                       class="tap block space-y-2.5">
                                        <div class="flex items-center gap-3">
                                            <x-ui.badge-avatar :color="$card->color" icon="credit-card" class="size-9 rounded-xl" />
                                            <span class="min-w-0 flex-1 leading-tight">
                                                <span class="block truncate font-medium">{{ $card->name }}</span>
                                                <span class="block truncate text-xs text-muted">Cartão de crédito</span>
                                            </span>
                                        </div>

                                        <div class="grid grid-cols-[minmax(0,1fr)_auto] gap-3 rounded-2xl bg-canvas p-3">
                                            <div class="min-w-0">
                                                <p class="text-xs text-muted">Disponível</p>
                                                <x-ui.money :value="$available" class="mt-0.5 block truncate text-sm font-semibold" />
                                            </div>
                                            <div class="min-w-0 text-right">
                                                <p class="whitespace-nowrap text-xs text-muted">Fatura atual (Venc. {{ $inv->due_date->format('d/m') }})</p>
                                                <x-ui.money :value="$invTotal > 0 ? -$invTotal : 0" @class(['mt-0.5 block truncate text-sm font-semibold', 'text-expense' => $invTotal > 0]) />
                                            </div>
                                        </div>
                                    </a>
                                @endforeach
                            </div>

                            <a href="{{ route('cards') }}" wire:navigate
                               class="tap mt-4 block w-full rounded-xl border border-brand px-4 py-2.5 text-center text-sm font-semibold text-brand hover:bg-brand/10">
                                Gerenciar cartões
                            </a>
                        </x-ui.card>
                    @endif
                    @break

                @case('pending')
                    @if ($pending->isNotEmpty())
                        <x-ui.section wire:key="home-block-pending" title="Contas a pagar e receber" class="!px-0">
                            <x-ui.card class="divide-y divide-line/60 overflow-hidden">
                                @foreach ($pending as $row)
                                    <div wire:key="pending-{{ $row['kind'] }}-{{ $row['id'] }}"><x-ui.entry-row :row="$row" variant="minimal" /></div>
                                @endforeach
                                <x-ui.list-item icon="clock" icon-class="bg-amber-100 text-amber-600 dark:bg-amber-950 dark:text-amber-300" label="Ver todos os pendentes" :href="route('transactions', ['status' => 'pending'])" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('balance_chart')
                    @if ($balanceChart)
                        <x-ui.section wire:key="home-block-balance-chart" title="Evolução do saldo" class="!px-0">
                            <x-ui.card class="p-4">
                                <x-ui.chart :config="$balanceChart" height="h-56" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('income_expense_chart')
                    @if ($incomeExpenseChart)
                        <x-ui.section wire:key="home-block-income-expense-chart" title="Receitas × despesas" class="!px-0">
                            <x-ui.card class="p-4">
                                <x-ui.chart :config="$incomeExpenseChart" height="h-52" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('monthly_result_chart')
                    @if ($monthlyResultChart)
                        <x-ui.section wire:key="home-block-monthly-result-chart" title="Resultado mensal" class="!px-0">
                            <x-ui.card class="p-4">
                                <x-ui.chart :config="$monthlyResultChart" height="h-52" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('projection_chart')
                    @if ($projectionChart)
                        <x-ui.section wire:key="home-block-projection-chart" title="Previsão de saldo" class="!px-0">
                            <x-ui.card class="p-4">
                                <x-ui.chart :config="$projectionChart" height="h-52" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('category_chart')
                    @if ($categoryChart)
                        <x-ui.section wire:key="home-block-category-chart" title="Despesas de {{ mb_strtolower($monthLabel) }}" class="!px-0">
                            <x-ui.card class="flex items-center gap-4 p-4">
                                <div class="relative size-32 shrink-0">
                                    <x-ui.chart :config="$categoryChart" height="size-32" />
                                    <div class="pointer-events-none absolute inset-0 grid place-items-center text-center">
                                        <span><span class="block text-[10px] text-muted">Total</span><x-ui.money :value="$categoryChart['total']" class="text-xs font-semibold" /></span>
                                    </div>
                                </div>
                                <div class="min-w-0 flex-1 space-y-1.5 text-sm">
                                    @foreach ($categoryChart['legendItems'] as [$label, $color, $value])
                                        <div class="flex items-center gap-2">
                                            <span class="size-2.5 shrink-0 rounded-full" style="background-color: {{ $color }}"></span>
                                            <span class="min-w-0 flex-1 truncate">{{ $label }}</span>
                                            <x-ui.money :value="$value" class="text-xs text-muted" />
                                        </div>
                                    @endforeach
                                </div>
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('income_category_chart')
                    @if ($incomeCategoryChart)
                        <x-ui.section wire:key="home-block-income-category-chart" title="Receitas de {{ mb_strtolower($monthLabel) }}" class="!px-0">
                            <x-ui.card class="flex items-center gap-4 p-4">
                                <div class="relative size-32 shrink-0">
                                    <x-ui.chart :config="$incomeCategoryChart" height="size-32" />
                                    <div class="pointer-events-none absolute inset-0 grid place-items-center text-center">
                                        <span><span class="block text-[10px] text-muted">Total</span><x-ui.money :value="$incomeCategoryChart['total']" class="text-xs font-semibold" /></span>
                                    </div>
                                </div>
                                <div class="min-w-0 flex-1 space-y-1.5 text-sm">
                                    @foreach ($incomeCategoryChart['legendItems'] as [$label, $color, $value])
                                        <div class="flex items-center gap-2">
                                            <span class="size-2.5 shrink-0 rounded-full" style="background-color: {{ $color }}"></span>
                                            <span class="min-w-0 flex-1 truncate">{{ $label }}</span>
                                            <x-ui.money :value="$value" class="text-xs text-muted" />
                                        </div>
                                    @endforeach
                                </div>
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('cards_chart')
                    @if ($cardsChart)
                        <x-ui.section wire:key="home-block-cards-chart" title="Faturas por cartão" class="!px-0">
                            <x-ui.card class="p-4">
                                <x-ui.chart :config="$cardsChart" height="h-52" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('budgets')
                    @if ($budgets->isNotEmpty())
                        <x-ui.section wire:key="home-block-budgets" title="Orçamentos" class="!px-0">
                            <x-ui.card class="divide-y divide-line overflow-hidden">
                                @foreach ($budgets as $row)
                                    <a href="{{ route('planning') }}" wire:navigate wire:key="hb-{{ $row['category']->id }}" class="tap block px-4 py-3 hover:bg-card-hover">
                                        <span class="flex items-center justify-between gap-3 text-sm">
                                            <span class="truncate font-medium">{{ $row['category']->name }}</span>
                                            <span class="text-xs text-muted"><x-ui.money :value="$row['spent']" /> / <x-ui.money :value="$row['budget']" /></span>
                                        </span>
                                        <x-ui.progress :pct="$row['pct']" class="mt-2" />
                                    </a>
                                @endforeach
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break

                @case('investments')
                    @if ($hasInvestments)
                        <a wire:key="home-block-investments" href="{{ route('investments') }}" wire:navigate class="tap flex items-center gap-3 rounded-2xl border border-line bg-card p-4 hover:bg-card-hover">
                            <x-ui.badge-avatar color="#4f46e5" icon="arrow-trending-up" class="size-10" />
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium">Investimentos</span>
                                <span class="block text-xs text-muted">Separado do saldo geral</span>
                            </span>
                            <x-ui.money :value="$investedTotal" class="font-semibold" />
                            @svg('heroicon-o-chevron-right', 'size-5 text-muted')
                        </a>
                    @endif
                    @break

                @case('recent')
                    @if ($recent->isNotEmpty())
                        <x-ui.section wire:key="home-block-recent" title="Últimos lançamentos" class="!px-0">
                            <x-ui.card class="divide-y divide-line overflow-hidden">
                                @foreach ($recent as $row)
                                    <div wire:key="recent-{{ $row['id'] }}"><x-ui.entry-row :row="$row" :show-pay="false" /></div>
                                @endforeach
                                <x-ui.list-item icon="list-bullet" label="Ver extrato completo" :href="route('transactions')" />
                            </x-ui.card>
                        </x-ui.section>
                    @endif
                    @break
            @endswitch
        @endforeach

        @if ($cardsCount === 0 || ! $hasTransactions)
            <x-ui.section title="Primeiros passos" class="!px-0">
                <x-ui.card class="divide-y divide-line overflow-hidden">
                    @if (! $hasTransactions)
                        <x-ui.list-item icon="plus" label="Registre seu primeiro lançamento" description="Toque no + para lançar uma despesa ou receita"
                            x-data @click="$dispatch('open-sheet', 'entry-form'); $dispatch('open-entry', { kind: 'expense' })" :chevron="true" />
                    @endif
                    @if ($cardsCount === 0)
                        <x-ui.list-item icon="credit-card" icon-class="bg-violet-100 text-violet-600 dark:bg-violet-950 dark:text-violet-300" label="Adicione seus cartões" description="Faturas, limites e parcelas" :href="route('cards')" />
                    @endif
                    <x-ui.list-item icon="arrow-down-tray" icon-class="bg-sky-100 text-sky-600 dark:bg-sky-950 dark:text-sky-300" label="Instale o app" description="Acesso rápido pela tela inicial"
                        x-data x-show="! $store.install.standalone" @click="$store.install.prompt()" :chevron="true" />
                </x-ui.card>
            </x-ui.section>
        @endif

        <a href="{{ route('home.customize') }}" wire:navigate
           class="tap flex items-center justify-center gap-2 py-2 text-sm font-semibold text-brand hover:opacity-80">
            @svg('heroicon-o-device-phone-mobile', 'size-5')
            Customize os cards da sua tela inicial
        </a>
    </div>

    <x-ui.bottom-sheet name="balance-filter" title="Filtrar saldo">
        @if ($balanceFilter['options'] === [])
            <p class="text-sm text-muted">Crie categorias de contas (ex.: “Reserva de emergência”) e escolha a categoria de cada conta. Depois, filtre aqui para ver só o saldo delas.</p>
            <x-ui.button :href="route('accounts')" class="mt-4 w-full" wire:navigate>Cadastrar categorias</x-ui.button>
        @else
            <p class="text-sm text-muted">Marque as categorias de contas que devem ser somadas no saldo. Sem nada marcado, vale o saldo geral.</p>
            <div class="mt-4 divide-y divide-line overflow-hidden rounded-2xl border border-line">
                @foreach ($balanceFilter['options'] as $filterOption)
                    <label wire:key="bf-{{ $filterOption['id'] }}" class="tap flex cursor-pointer items-center gap-3 px-4 py-3 hover:bg-card-hover">
                        <input type="checkbox" wire:model.live="categoryFilter" value="{{ $filterOption['id'] }}" class="size-5 shrink-0 rounded accent-emerald-600">
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium">{{ $filterOption['name'] }}</span>
                            <span class="block text-sm text-muted">{{ $filterOption['count'] }} {{ $filterOption['count'] === 1 ? 'conta' : 'contas' }}</span>
                        </span>
                        <x-ui.money :value="$filterOption['total']" @class(['font-semibold', 'text-expense' => $filterOption['total'] < 0]) />
                    </label>
                @endforeach
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="clearCategoryFilter" :disabled="! $balanceFilter['active']">Limpar</x-ui.button>
                <x-ui.button type="button" x-on:click="close()">Concluir</x-ui.button>
            </div>
            <x-ui.button :href="route('accounts')" variant="ghost" class="mt-2 w-full" wire:navigate>Gerenciar categorias</x-ui.button>
        @endif
    </x-ui.bottom-sheet>
</div>
