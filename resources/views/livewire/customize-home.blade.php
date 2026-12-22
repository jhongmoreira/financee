<div>
    <x-ui.app-bar title="Customizar tela inicial" :back="route('home')" />

    <div class="space-y-5 px-4 pb-8 pt-2">
        <div class="flex items-start gap-3 rounded-2xl border border-line bg-card p-4 text-sm text-muted">
            @svg('heroicon-o-information-circle', 'mt-0.5 size-5 shrink-0 text-brand')
            <p>Escolha quais cards e gráficos aparecem na tela inicial e use as setas para definir a ordem. As alterações são salvas automaticamente.</p>
        </div>

        <x-ui.section title="Cards e gráficos" class="!px-0">
            <div class="space-y-2.5">
                @foreach ($items as $idx => $item)
                    @php
                        $meta = $definitions[$item['key']];
                        $isFirst = $idx === 0;
                        $isLast = $idx === count($items) - 1;
                    @endphp
                    <div wire:key="home-pref-{{ $item['key'] }}"
                         class="flex items-center gap-3 rounded-2xl border border-line bg-card px-3 py-3">
                        <div class="flex shrink-0 flex-col gap-0.5">
                            <button type="button" wire:click="moveUp('{{ $item['key'] }}')" @disabled($isFirst)
                                    aria-label="Subir {{ $meta['label'] }}"
                                    class="tap rounded-md p-1 text-muted hover:bg-canvas hover:text-ink disabled:opacity-25">
                                @svg('heroicon-m-chevron-up', 'size-4')
                            </button>
                            <button type="button" wire:click="moveDown('{{ $item['key'] }}')" @disabled($isLast)
                                    aria-label="Descer {{ $meta['label'] }}"
                                    class="tap rounded-md p-1 text-muted hover:bg-canvas hover:text-ink disabled:opacity-25">
                                @svg('heroicon-m-chevron-down', 'size-4')
                            </button>
                        </div>

                        <span @class([
                            'grid size-9 shrink-0 place-items-center rounded-xl',
                            'bg-brand/10 text-brand' => $item['enabled'] && $meta['kind'] === 'chart',
                            'bg-canvas text-ink' => $item['enabled'] && $meta['kind'] !== 'chart',
                            'bg-canvas text-muted opacity-60' => ! $item['enabled'],
                        ])>
                            @svg('heroicon-o-'.$meta['icon'], 'size-5')
                        </span>

                        <div class="min-w-0 flex-1 leading-tight">
                            <p @class(['truncate font-medium', 'text-muted' => ! $item['enabled']])>{{ $meta['label'] }}</p>
                            <p class="mt-0.5 truncate text-xs text-muted">{{ $meta['description'] }}</p>
                        </div>

                        <button type="button" role="switch" aria-checked="{{ $item['enabled'] ? 'true' : 'false' }}"
                                aria-label="Exibir {{ $meta['label'] }}"
                                wire:click="toggle('{{ $item['key'] }}')"
                                @class([
                                    'tap relative h-7 w-12 shrink-0 rounded-full transition-colors',
                                    'bg-brand' => $item['enabled'],
                                    'bg-line' => ! $item['enabled'],
                                ])>
                            <span @class([
                                'absolute top-0.5 size-6 rounded-full bg-white shadow transition-transform',
                                'left-0.5 translate-x-5' => $item['enabled'],
                                'left-0.5 translate-x-0' => ! $item['enabled'],
                            ])></span>
                        </button>
                    </div>
                @endforeach
            </div>
        </x-ui.section>

        <x-ui.section title="Estilo dos gráficos" class="!px-0">
            <x-ui.card class="divide-y divide-line">
                <div class="p-4">
                    <p class="text-sm font-medium">Evolução do saldo</p>
                    <p class="mt-0.5 text-xs text-muted">Escolha se o gráfico exibe só o saldo total ou também uma linha por conta.</p>
                    <div class="mt-3 grid grid-cols-2 gap-1 rounded-xl bg-canvas p-1 text-xs font-semibold">
                        <button type="button" wire:click="setBalanceChartMode('total')"
                                @class(['tap rounded-lg py-2', 'bg-card text-ink shadow-sm' => $balanceChartMode === 'total', 'text-muted' => $balanceChartMode !== 'total'])>
                            Apenas total
                        </button>
                        <button type="button" wire:click="setBalanceChartMode('accounts')"
                                @class(['tap rounded-lg py-2', 'bg-card text-ink shadow-sm' => $balanceChartMode === 'accounts', 'text-muted' => $balanceChartMode !== 'accounts'])>
                            Total + por conta
                        </button>
                    </div>
                </div>

                <div class="p-4">
                    <p class="text-sm font-medium">Receitas × despesas</p>
                    <p class="mt-0.5 text-xs text-muted">Formato exibido quando o card estiver ativado na tela inicial.</p>
                    <div class="mt-3 grid grid-cols-2 gap-1 rounded-xl bg-canvas p-1 text-xs font-semibold">
                        <button type="button" wire:click="setIncomeExpenseStyle('line')"
                                @class(['tap rounded-lg py-2', 'bg-card text-ink shadow-sm' => $incomeExpenseStyle === 'line', 'text-muted' => $incomeExpenseStyle !== 'line'])>
                            Linhas
                        </button>
                        <button type="button" wire:click="setIncomeExpenseStyle('bar')"
                                @class(['tap rounded-lg py-2', 'bg-card text-ink shadow-sm' => $incomeExpenseStyle === 'bar', 'text-muted' => $incomeExpenseStyle !== 'bar'])>
                            Barras
                        </button>
                    </div>
                </div>
            </x-ui.card>
        </x-ui.section>

        <x-ui.button type="button" variant="secondary" class="w-full" wire:click="resetDefaults">
            Restaurar padrão
        </x-ui.button>
    </div>
</div>
