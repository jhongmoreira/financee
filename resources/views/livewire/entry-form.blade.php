{{-- Formulário único de lançamento: UX limpa e rápida inspirada no Organizze, identidade visual do Financee --}}
<div x-data="{
        walletMode: 'all',
        dateOpen: false,
        invoiceOpen: false,
        focusAmountSync() {
            const panel = this.$el.querySelector('[data-sheet=entry-form]');
            const field = this.$el.querySelector('#f-amount');
            if (! panel || ! field) return;
            // iOS Safari/PWA só sobe o teclado se focus() rodar no mesmo gesto síncrono de toque
            // e com o input visível (sem display: none do x-show).
            if (getComputedStyle(panel).display === 'none') {
                panel.style.display = '';
            }
            panel.scrollTop = 0;
            field.focus({ preventScroll: true });
            const len = field.value.length;
            try { field.setSelectionRange(len, len); } catch {}
        },
        ensureAmountFocus() {
            this.$nextTick(() => {
                const panel = this.$el.querySelector('[data-sheet=entry-form]');
                const field = this.$el.querySelector('#f-amount');
                if (! panel || ! field) return;
                const active = document.activeElement;
                if (! active || active === document.body || ! panel.contains(active)) {
                    field.focus({ preventScroll: true });
                }
            });
        },
        openWallet(mode = 'all') {
            this.walletMode = mode;
            this.invoiceOpen = false;
            this.$dispatch('open-sheet', 'entry-wallet');
        },
     }"
     x-on:open-entry.window="dateOpen = false; invoiceOpen = false; focusAmountSync()"
     x-on:entry-form-ready.window="ensureAmountFocus()">

    <x-ui.bottom-sheet name="entry-form" :title="$editingId ? 'Editar lançamento' : 'Novo lançamento'" :bare="true">
        <form wire:submit="save" class="relative flex max-h-[90dvh] flex-col">
            {{-- Cabeçalho com tint suave da cor do tipo + abas + valor grande + botão pago --}}
            <div @class([
                'shrink-0 px-5 pb-5 pt-3 transition-colors',
                'bg-expense/10 dark:bg-expense/15' => $tab === 'expense',
                'bg-income/10 dark:bg-income/15' => $tab === 'income',
                'bg-sky-500/10 dark:bg-sky-500/15' => $tab === 'transfer',
            ])>
                <div class="mx-auto mb-3 h-1.5 w-10 rounded-full bg-ink/15 lg:hidden"></div>

                <div class="flex items-center justify-between gap-2">
                    @if ($editingId)
                        <h2 class="text-base font-semibold text-ink">Editar lançamento</h2>
                    @else
                        <div class="flex flex-1 items-center gap-1" role="tablist" aria-label="Tipo de lançamento">
                            @foreach ([
                                'expense' => ['Despesa', 'text-expense', 'bg-expense'],
                                'income' => ['Receita', 'text-income', 'bg-income'],
                                'transfer' => ['Transferência', 'text-sky-600 dark:text-sky-400', 'bg-sky-500'],
                            ] as $tabKey => [$tabLabel, $tabText, $tabBar])
                                <button type="button" role="tab" aria-selected="{{ $tab === $tabKey ? 'true' : 'false' }}"
                                        wire:key="tab-{{ $tabKey }}" wire:click="selectTab('{{ $tabKey }}')"
                                        @class([
                                            'tap relative flex-1 rounded-lg px-2 py-1.5 text-center text-sm font-semibold transition-colors',
                                            $tabText => $tab === $tabKey,
                                            'text-muted hover:text-ink' => $tab !== $tabKey,
                                        ])>
                                    {{ $tabLabel }}
                                    @if ($tab === $tabKey)
                                        <span class="mx-auto mt-1 block h-0.5 w-6 rounded-full {{ $tabBar }}"></span>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <button type="button" @click="$dispatch('close-sheet', 'entry-form')"
                            class="tap -mr-2 shrink-0 rounded-full p-2 text-muted hover:bg-ink/5 hover:text-ink" aria-label="Fechar">
                        @svg('heroicon-o-x-mark', 'size-5')
                    </button>
                </div>

                {{-- Campo de valor grande (sempre estável no DOM para manter o teclado aberto no iOS) --}}
                <div class="mt-4 flex items-center justify-end gap-2.5"
                     x-data="{
                        cents: @entangle('amount'),
                        get display() {
                            const v = Math.abs(parseInt(this.cents || 0));
                            return (v / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        },
                        set(abs, el) {
                            abs = Math.min(Math.max(0, abs), 9999999999999);
                            this.cents = abs;
                            el.value = this.display;
                            try { el.setSelectionRange(el.value.length, el.value.length); } catch {}
                        },
                        beforeinput(e) {
                            const abs = Math.abs(parseInt(this.cents || 0));
                            const type = e.inputType;
                            if (type === 'insertText' || type === 'insertReplacementText') {
                                e.preventDefault();
                                const digits = (e.data || '').replace(/\D/g, '');
                                if (digits) this.set(parseInt(String(abs) + digits), e.target);
                            } else if (type === 'insertFromPaste' || type === 'insertFromDrop') {
                                e.preventDefault();
                                const text = e.data ?? e.dataTransfer?.getData('text') ?? '';
                                this.set(parseInt(text.replace(/\D/g, '') || '0'), e.target);
                            } else if (type.startsWith('delete')) {
                                e.preventDefault();
                                this.set(type.includes('Word') || type.includes('Line') ? 0 : Math.floor(abs / 10), e.target);
                            }
                        },
                        input(e) {
                            this.set(parseInt(e.target.value.replace(/\D/g, '').slice(-13) || '0'), e.target);
                        },
                     }">
                    <button type="button" x-show="parseInt(cents || 0) !== 0" x-cloak
                            @click="set(0, $refs.amountField); $refs.amountField.focus()"
                            class="tap shrink-0 rounded-full p-1 text-muted hover:bg-ink/5 hover:text-ink" aria-label="Limpar valor">
                        @svg('heroicon-m-x-circle', 'size-5')
                    </button>

                    <span class="text-lg font-medium text-muted">R$</span>

                    <input id="f-amount" type="text" inputmode="numeric" autocomplete="off"
                           :value="display" x-ref="amountField"
                           @beforeinput="beforeinput($event)" @input="input($event)"
                           @focus="$nextTick(() => { try { $event.target.setSelectionRange(99, 99) } catch {} })"
                           aria-label="Valor"
                           @class([
                               'min-w-0 flex-1 bg-transparent text-right text-4xl font-bold tabular-nums outline-none',
                               'text-expense' => $tab === 'expense',
                               'text-income' => $tab === 'income',
                               'text-sky-600 dark:text-sky-400' => $tab === 'transfer',
                           ])>

                    @if ($kind !== 'card')
                        <button type="button" wire:click="togglePaid"
                                @class([
                                    'tap shrink-0 rounded-full p-1 transition-colors',
                                    'text-income' => $paid,
                                    'text-muted/60 hover:text-muted' => ! $paid,
                                ])
                                title="{{ $paid ? match ($tab) { 'income' => 'Recebido', 'transfer' => 'Efetivada', default => 'Pago' } : match ($tab) { 'income' => 'Previsto', 'transfer' => 'Agendada', default => 'Pendente' } }}"
                                aria-label="{{ $paid ? match ($tab) { 'income' => 'Marcar como previsto', 'transfer' => 'Marcar como agendada', default => 'Marcar como pendente' } : match ($tab) { 'income' => 'Marcar como recebido', 'transfer' => 'Marcar como efetivada', default => 'Marcar como pago' } }}">
                            @svg($paid ? 'heroicon-s-check-circle' : 'heroicon-o-check-circle', 'size-8')
                        </button>
                    @endif
                </div>
                @error('amount')
                    <p class="mt-1 text-right text-xs font-medium text-rose-600 dark:text-rose-400">{{ $message }}</p>
                @enderror
                @if ($kind === 'card' && $is_refund)
                    <p class="mt-1 text-right text-xs font-medium text-income">Estorno / crédito na fatura</p>
                @endif
            </div>

            {{-- Corpo rolável com divisórias limpas --}}
            <div class="flex-1 overflow-y-auto overscroll-contain pb-24">
                {{-- Banner de escopo em edição (fixo / parcelado) --}}
                @if ($recurrence)
                    <div class="border-b border-line bg-sky-500/10 px-5 py-3 text-sm">
                        <p class="font-medium text-sky-700 dark:text-sky-300">@svg('heroicon-m-arrow-path', 'inline size-4') Lançamento fixo · {{ mb_strtolower($recurrence->frequencyLabel()) }}</p>
                        <p class="mb-2 mt-1 text-xs text-muted">Aplicar alterações e exclusão em:</p>
                        <div class="grid grid-cols-2 gap-1 rounded-xl bg-card p-1 text-xs font-semibold">
                            @foreach (['this' => 'Só este', 'future' => 'Este e os próximos'] as $scopeKey => $scopeLabel)
                                <label wire:key="rscope-{{ $scopeKey }}" @class(['tap cursor-pointer rounded-lg py-2 text-center', 'bg-sky-600 text-white' => $scope === $scopeKey, 'text-muted' => $scope !== $scopeKey])>
                                    <input type="radio" wire:model.live="scope" value="{{ $scopeKey }}" class="sr-only"> {{ $scopeLabel }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($plan)
                    <div class="border-b border-line bg-violet-500/10 px-5 py-3 text-sm">
                        <p class="font-medium text-violet-700 dark:text-violet-300">Parcela de "{{ $plan->description }}" · {{ $plan->installments }}x · total {{ \App\Support\Money::format($plan->total_amount) }}</p>
                        <p class="mb-2 mt-1 text-xs text-muted">Aplicar alterações e exclusão em:</p>
                        <div class="grid grid-cols-3 gap-1 rounded-xl bg-card p-1 text-xs font-semibold">
                            @foreach (['this' => 'Só esta', 'future' => 'Esta e próximas', 'all' => 'Todas'] as $scopeKey => $scopeLabel)
                                <label wire:key="scope-{{ $scopeKey }}" @class(['tap cursor-pointer rounded-lg py-2 text-center', 'bg-violet-600 text-white' => $scope === $scopeKey, 'text-muted' => $scope !== $scopeKey])>
                                    <input type="radio" wire:model.live="scope" value="{{ $scopeKey }}" class="sr-only"> {{ $scopeLabel }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="divide-y divide-line">
                    {{-- Descrição com sugestões recentes --}}
                    <div class="relative px-5 py-3.5" wire:key="desc-{{ md5(json_encode($suggestions)) }}"
                         x-data="{
                            items: @js($suggestions),
                            q: '',
                            open: false,
                            norm(t) { return (t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim() },
                            get matches() {
                                const q = this.norm(this.q);
                                const list = q ? this.items.filter(i => this.norm(i).includes(q) && this.norm(i) !== q) : this.items;
                                return list.slice(0, 5);
                            },
                            pick(value) {
                                this.q = value;
                                this.$refs.descInput.value = value;
                                this.open = false;
                                $wire.set('description', value);
                            },
                         }"
                         x-init="q = $refs.descInput.value"
                         x-on:click.outside="open = false">
                        <p class="mb-1 text-xs font-medium text-muted">Descrição</p>
                        <div class="flex items-center gap-3">
                            @svg('heroicon-o-pencil', 'size-5 shrink-0 text-muted')
                            <input type="text" x-ref="descInput" wire:model.blur="description" autocomplete="off" maxlength="120"
                                   x-on:focus="q = $event.target.value; open = true" x-on:input="q = $event.target.value; open = true"
                                   x-on:keydown.escape="open = false"
                                   placeholder="{{ $tab === 'transfer' ? 'Adicione uma descrição (opcional)' : 'Adicione a descrição' }}"
                                   aria-label="Descrição"
                                   class="min-w-0 flex-1 bg-transparent py-1 text-base text-ink placeholder:text-muted/70 outline-none">
                        </div>
                        @error('description') <p class="mt-1 pl-8 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror

                        <div x-show="open && matches.length" x-cloak x-transition.opacity.duration.100ms
                             class="absolute inset-x-5 top-full z-20 -mt-1 overflow-hidden rounded-xl border border-line bg-card shadow-lg">
                            <p class="px-4 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wider text-muted" x-text="q ? 'Sugestões' : 'Recentes'"></p>
                            <template x-for="item in matches" :key="item">
                                <button type="button" x-on:mousedown.prevent x-on:click="pick(item)"
                                        class="tap flex w-full items-center gap-2 px-4 py-2.5 text-left hover:bg-card-hover">
                                    @svg('heroicon-o-clock', 'size-4 shrink-0 text-muted')
                                    <span class="truncate" x-text="item"></span>
                                </button>
                            </template>
                        </div>
                    </div>

                    @if ($tab === 'transfer')
                        {{-- Origem e destino --}}
                        <button type="button" @click="openWallet('from')" class="tap block w-full px-5 py-3.5 text-left hover:bg-card-hover">
                            <span class="mb-1.5 block text-xs font-medium text-muted">De</span>
                            <span class="flex items-center gap-3">
                                @if ($selectedAccount)
                                    @if ($selectedAccount->institution && $selectedAccount->institution->type !== 'other')
                                        <x-ui.badge-avatar :color="$selectedAccount->color" :text="$selectedAccount->institution->short" class="size-8" />
                                    @else
                                        <x-ui.badge-avatar :color="$selectedAccount->color" :icon="$selectedAccount->typeIcon()" class="size-8" />
                                    @endif
                                    <span class="min-w-0 flex-1 truncate font-medium">{{ $selectedAccount->name }}</span>
                                @else
                                    <span class="grid size-8 shrink-0 place-items-center rounded-full bg-canvas text-muted">@svg('heroicon-o-building-library', 'size-4')</span>
                                    <span class="min-w-0 flex-1 truncate text-muted">Selecione a conta de origem</span>
                                @endif
                                @svg('heroicon-o-chevron-right', 'size-4 shrink-0 text-muted')
                            </span>
                            @error('account_id') <span class="mt-1 block pl-11 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</span> @enderror
                        </button>

                        <button type="button" @click="openWallet('to')" class="tap block w-full px-5 py-3.5 text-left hover:bg-card-hover">
                            <span class="mb-1.5 block text-xs font-medium text-muted">Para</span>
                            <span class="flex items-center gap-3">
                                @if ($selectedToAccount)
                                    @if ($selectedToAccount->institution && $selectedToAccount->institution->type !== 'other')
                                        <x-ui.badge-avatar :color="$selectedToAccount->color" :text="$selectedToAccount->institution->short" class="size-8" />
                                    @else
                                        <x-ui.badge-avatar :color="$selectedToAccount->color" :icon="$selectedToAccount->typeIcon()" class="size-8" />
                                    @endif
                                    <span class="min-w-0 flex-1 truncate font-medium">{{ $selectedToAccount->name }}</span>
                                @else
                                    <span class="grid size-8 shrink-0 place-items-center rounded-full bg-canvas text-muted">@svg('heroicon-o-building-library', 'size-4')</span>
                                    <span class="min-w-0 flex-1 truncate text-muted">Selecione a conta de destino</span>
                                @endif
                                @svg('heroicon-o-chevron-right', 'size-4 shrink-0 text-muted')
                            </span>
                            @error('to_account_id') <span class="mt-1 block pl-11 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</span> @enderror
                        </button>
                    @else
                        {{-- Categoria --}}
                        <button type="button" @click="$dispatch('open-sheet', 'entry-category')"
                                class="tap block w-full px-5 py-3.5 text-left hover:bg-card-hover">
                            <span class="mb-1.5 block text-xs font-medium text-muted">Categoria</span>
                            <span class="flex items-center gap-3">
                                @if ($selectedCategory)
                                    <span class="grid size-8 shrink-0 place-items-center rounded-full text-white" style="background-color: {{ $selectedCategory->color }}">
                                        @svg('heroicon-o-'.\App\Support\Palette::safeIcon($selectedCategory->icon), 'size-4')
                                    </span>
                                    <span class="min-w-0 flex-1 truncate font-medium">{{ $selectedCategory->name }}</span>
                                @else
                                    <span class="grid size-8 shrink-0 place-items-center rounded-full bg-canvas text-muted">
                                        @svg('heroicon-o-list-bullet', 'size-4')
                                    </span>
                                    <span class="min-w-0 flex-1 truncate text-muted">Sem categoria</span>
                                @endif
                                @svg('heroicon-o-chevron-right', 'size-4 shrink-0 text-muted')
                            </span>
                            @error('category_id') <span class="mt-1 block pl-11 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</span> @enderror
                        </button>

                        {{-- Pago com / Recebido em (seletor unificado + popover de fatura quando cartão) --}}
                        <div class="relative px-5 py-3.5" x-on:click.outside="invoiceOpen = false">
                            <p class="mb-1.5 text-xs font-medium text-muted">{{ $tab === 'income' ? 'Recebido em' : 'Pago com' }}</p>
                            <div class="flex items-center justify-between gap-3">
                                <button type="button" @click="openWallet(@js($editingId && ($planId || $recurrenceId) ? ($kind === 'card' ? 'cards' : 'accounts') : 'all'))" class="tap flex min-w-0 flex-1 items-center gap-3 text-left">
                                    @if ($kind === 'card' && $selectedCard)
                                        <x-ui.badge-avatar :color="$selectedCard->color" icon="credit-card" class="size-8 rounded-xl" />
                                        <span class="min-w-0 flex-1 truncate font-medium">{{ $selectedCard->name }}</span>
                                    @elseif ($selectedAccount)
                                        @if ($selectedAccount->institution && $selectedAccount->institution->type !== 'other')
                                            <x-ui.badge-avatar :color="$selectedAccount->color" :text="$selectedAccount->institution->short" class="size-8" />
                                        @else
                                            <x-ui.badge-avatar :color="$selectedAccount->color" :icon="$selectedAccount->typeIcon()" class="size-8" />
                                        @endif
                                        <span class="min-w-0 flex-1 truncate font-medium">{{ $selectedAccount->name }}</span>
                                    @else
                                        <span class="grid size-8 shrink-0 place-items-center rounded-full bg-canvas text-muted">@svg('heroicon-o-wallet', 'size-4')</span>
                                        <span class="min-w-0 flex-1 truncate text-muted">Selecione conta ou cartão</span>
                                    @endif
                                </button>

                                @if ($kind === 'card' && ! $planId && $invoiceChoices !== [])
                                    <button type="button" @click="invoiceOpen = ! invoiceOpen"
                                            class="tap shrink-0 rounded-lg px-2 py-1 text-sm font-medium text-brand hover:bg-brand/10">
                                        {{ $currentInvoiceLabel }}
                                    </button>
                                @endif
                            </div>

                            @if ($kind === 'card' && ! $planId && $invoiceChoices !== [])
                                <div x-show="invoiceOpen" x-cloak x-transition.opacity.duration.120ms
                                     class="absolute right-4 top-1/2 z-30 w-44 -translate-y-1/2 overflow-hidden rounded-2xl border border-line bg-card py-1.5 shadow-xl">
                                    @foreach ($invoiceChoices as $invRef => $invItem)
                                        <button type="button" wire:key="inv-{{ $invRef }}"
                                                wire:click="selectInvoice('{{ $invRef }}')"
                                                @click="invoiceOpen = false"
                                                @class([
                                                    'tap flex w-full items-center justify-between px-4 py-2.5 text-left text-sm transition-colors',
                                                    'bg-canvas font-semibold text-brand' => $invoice_ref === $invRef,
                                                    'text-muted hover:bg-card-hover hover:text-ink' => $invoice_ref !== $invRef,
                                                ])>
                                            <span>{{ $invItem['month'] }}</span>
                                            <span class="text-[11px] opacity-75">{{ $invItem['due'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif

                            @error('account_id') <p class="mt-1 pl-11 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                            @error('credit_card_id') <p class="mt-1 pl-11 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                            @error('invoice_ref') <p class="mt-1 pl-11 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    {{-- Data --}}
                    @unless ($planId && $kind === 'card')
                        <div class="px-5 py-3.5">
                            <button type="button" @click="dateOpen = ! dateOpen" class="tap block w-full text-left">
                                <span class="mb-1.5 block text-xs font-medium text-muted">{{ $kind === 'card' ? 'Data da compra' : 'Data' }}</span>
                                <span class="flex items-center gap-3">
                                    @svg('heroicon-o-calendar', 'size-5 shrink-0 text-muted')
                                    <span class="min-w-0 flex-1 font-medium">{{ $dateLabel }}</span>
                                    @svg('heroicon-o-chevron-down', 'size-4 shrink-0 text-muted transition-transform')
                                </span>
                            </button>

                            <div x-show="dateOpen" x-cloak x-transition.opacity.duration.120ms class="mt-3 flex gap-2 pl-8">
                                <button type="button" wire:click="setDate('today')" @click="dateOpen = false"
                                        @class(['tap rounded-full px-3.5 py-1.5 text-sm font-medium', 'bg-brand text-white' => $isToday, 'bg-canvas text-ink' => ! $isToday])>Hoje</button>
                                <button type="button" wire:click="setDate('yesterday')" @click="dateOpen = false"
                                        @class(['tap rounded-full px-3.5 py-1.5 text-sm font-medium', 'bg-brand text-white' => $isYesterday, 'bg-canvas text-ink' => ! $isYesterday])>Ontem</button>
                                <input type="date" wire:model.live="date" aria-label="Outra data" @change="dateOpen = false"
                                       @class(['min-w-0 flex-1 rounded-full border px-3.5 py-1.5 text-sm outline-none focus:border-brand',
                                           'border-brand bg-brand-soft font-medium text-brand-strong' => ! $isToday && ! $isYesterday,
                                           'border-line bg-canvas' => $isToday || $isYesterday])>
                            </div>
                            @error('date') <p class="mt-1 pl-8 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p> @enderror
                        </div>
                    @endunless

                    {{-- Repetir lançamento (somente novo lançamento e não estorno/transferência) --}}
                    @if (! $editingId && $tab !== 'transfer' && ! ($kind === 'card' && $is_refund))
                        <div class="px-5 py-3.5">
                            <p class="mb-2.5 text-xs font-medium text-muted">Repetir lançamento</p>
                            <div class="flex flex-wrap items-center gap-2.5">
                                <button type="button" @click="$dispatch('open-sheet', 'entry-fixed')"
                                        @class([
                                            'tap inline-flex items-center gap-1.5 rounded-full border px-4 py-1.5 text-sm font-medium transition-colors',
                                            'border-brand bg-brand/10 text-brand-strong' => $repeat === 'fixed',
                                            'border-line text-muted hover:text-ink' => $repeat !== 'fixed',
                                        ])>
                                    <span>Fixo{{ $repeat === 'fixed' ? ' · '.mb_strtolower(\App\Models\Recurrence::FREQUENCIES[$frequency][0] ?? 'mensal') : '' }}</span>
                                </button>

                                @unless ($kind === 'card' && $repeat === 'fixed')
                                    <button type="button" wire:click="setRepeat('installments')" @click="$dispatch('open-sheet', 'entry-installments')"
                                            @class([
                                                'tap inline-flex items-center gap-1.5 rounded-full border px-4 py-1.5 text-sm font-medium transition-colors',
                                                'border-brand bg-brand/10 text-brand-strong' => $repeat === 'installments' && $installments > 1,
                                                'border-line text-muted hover:text-ink' => ! ($repeat === 'installments' && $installments > 1),
                                            ])>
                                        <span>{{ $repeat === 'installments' && $installments > 1 ? 'Parcelado · '.$installments.'x' : 'Parcelado' }}</span>
                                    </button>
                                @endunless

                                @if ($repeat !== 'none')
                                    <button type="button" wire:click="setRepeat('none')" class="tap rounded-full p-1 text-muted hover:bg-canvas hover:text-ink" aria-label="Remover repetição">
                                        @svg('heroicon-m-x-mark', 'size-4')
                                    </button>
                                @endif
                            </div>

                            @if ($repeat === 'installments' && $installments > 1 && $amount > 0)
                                @php
                                    $previewTotal = $installment_mode === 'parcel' ? $amount * $installments : $amount;
                                    $previewParts = \App\Models\InstallmentPlan::split($previewTotal, $installments);
                                @endphp
                                <p class="mt-2 text-xs text-muted">
                                    {{ $installments }}x de <strong class="text-ink">{{ \App\Support\Money::format($previewParts[1]) }}</strong>
                                    @if ($previewParts[0] !== $previewParts[1]) (1ª de {{ \App\Support\Money::format($previewParts[0]) }}) @endif
                                    · total {{ \App\Support\Money::format($previewTotal) }}
                                </p>
                            @endif
                        </div>
                    @endif

                    {{-- Mais detalhes (recolhido por padrão) --}}
                    <div class="px-5 py-3.5">
                        <button type="button" wire:click="$toggle('showMore')"
                                class="tap flex w-full items-center justify-center gap-1.5 py-1 text-sm font-medium text-muted hover:text-ink">
                            <span>{{ $showMore ? 'Menos detalhes' : 'Mais detalhes' }}</span>
                            @svg($showMore ? 'heroicon-m-chevron-up' : 'heroicon-m-chevron-down', 'size-4')
                        </button>

                        @if ($showMore)
                            <div class="mt-3 space-y-4">
                                @if (! $editingId && $repeat === 'fixed' && $kind !== 'card')
                                    <x-ui.input label="Até (opcional)" name="end_date" type="date" wire:model="end_date" />
                                    <x-ui.toggle wire:model="auto_mark_paid" label="Débito automático" description="Marca como pago sozinho no dia." />
                                @endif

                                @if ($tab !== 'transfer')
                                    <div>
                                        <label for="f-notes" class="mb-1.5 block text-xs font-medium text-muted">Observação</label>
                                        <textarea id="f-notes" wire:model="notes" rows="2" maxlength="1000" placeholder="Opcional..."
                                                  class="block w-full rounded-xl border border-line bg-canvas px-4 py-2.5 text-sm outline-none focus:border-brand focus:ring-4 focus:ring-brand/15"></textarea>
                                    </div>
                                @endif

                                @if ($editingId)
                                    <div class="space-y-2 pt-1">
                                        @if ($planId && $kind === 'card')
                                            <x-ui.button type="button" variant="ghost" class="w-full" wire:click="anticipate"
                                                wire:confirm="Antecipar as parcelas futuras deste parcelamento para a fatura atual?">
                                                @svg('heroicon-o-forward', 'size-5') Antecipar parcelas futuras
                                            </x-ui.button>
                                        @endif
                                        <x-ui.button type="button" variant="secondary" class="w-full !text-rose-600 dark:!text-rose-400"
                                            wire:click="delete" wire:confirm="{{ $planId || $recurrence ? 'Excluir no escopo escolhido?' : 'Excluir este lançamento?' }}">
                                            @svg('heroicon-o-trash', 'size-4') Excluir lançamento
                                        </x-ui.button>
                                    </div>
                                @else
                                    <x-ui.button type="button" variant="ghost" class="w-full" wire:click="save(true)">Salvar e criar outro</x-ui.button>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Botão circular flutuante de salvar --}}
            <div class="pointer-events-none fixed inset-x-0 bottom-4 mb-safe z-10 flex justify-center lg:absolute lg:mb-0">
                <button type="submit" aria-label="{{ $editingId ? 'Salvar alterações' : 'Salvar lançamento' }}"
                        class="tap pointer-events-auto grid size-14 place-items-center rounded-full bg-brand text-white shadow-lg shadow-emerald-900/25 hover:bg-brand-strong">
                    @svg('heroicon-m-check', 'size-7')
                </button>
            </div>
        </form>
    </x-ui.bottom-sheet>

    {{-- Sub-sheet: Seletor unificado de contas e cartões --}}
    <x-ui.bottom-sheet name="entry-wallet" title="Selecione uma carteira" z-index="z-[60]">
        <div class="space-y-5">
            <div x-show="walletMode !== 'cards'">
                <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-muted">Contas</p>
                <div class="divide-y divide-line">
                    @forelse ($accountModels as $accItem)
                        <button type="button" wire:key="wallet-acc-{{ $accItem->id }}"
                                @click="
                                    if (walletMode === 'from') $wire.selectTransferAccount('from', '{{ $accItem->id }}');
                                    else if (walletMode === 'to') $wire.selectTransferAccount('to', '{{ $accItem->id }}');
                                    else $wire.selectAccount('{{ $accItem->id }}');
                                    $dispatch('close-sheet', 'entry-wallet');
                                "
                                class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                            @if ($accItem->institution && $accItem->institution->type !== 'other')
                                <x-ui.badge-avatar :color="$accItem->color" :text="$accItem->institution->short" class="size-9" />
                            @else
                                <x-ui.badge-avatar :color="$accItem->color" :icon="$accItem->typeIcon()" class="size-9" />
                            @endif
                            <span class="min-w-0 flex-1 truncate font-medium">{{ $accItem->name }}</span>
                            <template x-if="(walletMode === 'to' && @js((string) $to_account_id) === @js((string) $accItem->id)) || (walletMode !== 'to' && @js($kind !== 'card' && (string) $account_id === (string) $accItem->id))">
                                @svg('heroicon-m-check', 'size-5 shrink-0 text-brand')
                            </template>
                        </button>
                    @empty
                        <p class="py-3 text-sm text-muted">Nenhuma conta cadastrada.</p>
                    @endforelse
                </div>
            </div>

            <div x-show="walletMode === 'all' || walletMode === 'cards'">
                <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-muted">Cartões de crédito</p>
                <div class="divide-y divide-line">
                    @forelse ($cardModels as $cardItem)
                        <button type="button" wire:key="wallet-card-{{ $cardItem->id }}"
                                wire:click="selectCard('{{ $cardItem->id }}')"
                                @click="$dispatch('close-sheet', 'entry-wallet')"
                                class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                            <x-ui.badge-avatar :color="$cardItem->color" icon="credit-card" class="size-9 rounded-xl" />
                            <span class="min-w-0 flex-1 truncate font-medium">{{ $cardItem->name }}</span>
                            @if ($kind === 'card' && (string) $credit_card_id === (string) $cardItem->id)
                                @svg('heroicon-m-check', 'size-5 shrink-0 text-brand')
                            @endif
                        </button>
                    @empty
                        <p class="py-3 text-sm text-muted">Nenhum cartão cadastrado.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </x-ui.bottom-sheet>

    {{-- Sub-sheet: Seletor de categoria --}}
    <x-ui.bottom-sheet name="entry-category" title="Selecione uma categoria" z-index="z-[60]">
        <div class="space-y-4">
            @if ($recentCategories->isNotEmpty())
                <div>
                    <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-muted">Recentes</p>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($recentCategories as $recentCat)
                            <button type="button" wire:key="cat-recent-{{ $recentCat->id }}"
                                    wire:click="selectCategory('{{ $recentCat->id }}')"
                                    @click="$dispatch('close-sheet', 'entry-category')"
                                    @class([
                                        'tap flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-sm font-medium',
                                        'border-transparent text-white' => (string) $category_id === (string) $recentCat->id,
                                        'border-line bg-canvas text-ink' => (string) $category_id !== (string) $recentCat->id,
                                    ])
                                    @if ((string) $category_id === (string) $recentCat->id) style="background-color: {{ $recentCat->color }}" @endif>
                                @svg('heroicon-o-'.\App\Support\Palette::safeIcon($recentCat->icon), 'size-4')
                                {{ $recentCat->name }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="divide-y divide-line">
                <button type="button" wire:click="selectCategory(null)" @click="$dispatch('close-sheet', 'entry-category')"
                        class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                    <span class="grid size-8 shrink-0 place-items-center rounded-full bg-canvas text-muted">@svg('heroicon-o-list-bullet', 'size-4')</span>
                    <span class="min-w-0 flex-1 truncate font-medium text-muted">Sem categoria</span>
                    @if (! $category_id)
                        @svg('heroicon-m-check', 'size-5 shrink-0 text-brand')
                    @endif
                </button>

                @foreach ($categoryRoots as $catRoot)
                    <div wire:key="cat-root-{{ $catRoot->id }}">
                        <button type="button" wire:click="selectCategory('{{ $catRoot->id }}')" @click="$dispatch('close-sheet', 'entry-category')"
                                class="tap flex w-full items-center gap-3 py-3 text-left hover:bg-card-hover">
                            <span class="grid size-8 shrink-0 place-items-center rounded-full text-white" style="background-color: {{ $catRoot->color }}">
                                @svg('heroicon-o-'.\App\Support\Palette::safeIcon($catRoot->icon), 'size-4')
                            </span>
                            <span class="min-w-0 flex-1 truncate font-medium">{{ $catRoot->name }}</span>
                            @if ((string) $category_id === (string) $catRoot->id)
                                @svg('heroicon-m-check', 'size-5 shrink-0 text-brand')
                            @endif
                        </button>
                        @foreach ($catRoot->children as $catChild)
                            <button type="button" wire:key="cat-child-{{ $catChild->id }}"
                                    wire:click="selectCategory('{{ $catChild->id }}')" @click="$dispatch('close-sheet', 'entry-category')"
                                    class="tap flex w-full items-center gap-3 py-2.5 pl-11 pr-1 text-left hover:bg-card-hover">
                                <span class="grid size-6 shrink-0 place-items-center rounded-full text-white" style="background-color: {{ $catChild->color ?: $catRoot->color }}">
                                    @svg('heroicon-o-'.\App\Support\Palette::safeIcon($catChild->icon ?: $catRoot->icon), 'size-3.5')
                                </span>
                                <span class="min-w-0 flex-1 truncate text-sm">{{ $catChild->name }}</span>
                                @if ((string) $category_id === (string) $catChild->id)
                                    @svg('heroicon-m-check', 'size-5 shrink-0 text-brand')
                                @endif
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
    </x-ui.bottom-sheet>

    {{-- Sub-sheet: Lançamento fixo --}}
    <x-ui.bottom-sheet name="entry-fixed" title="Fixo em:" z-index="z-[60]">
        <div class="space-y-6">
            <div>
                <p class="mb-3 text-sm font-medium text-muted">Periodicidade</p>
                <div class="flex flex-wrap gap-2">
                    @foreach (\App\Models\Recurrence::FREQUENCIES as $freqKey => $freqMeta)
                        <button type="button" wire:key="freq-{{ $freqKey }}"
                                wire:click="$set('frequency', '{{ $freqKey }}'); $set('repeat', 'fixed')"
                                @class([
                                    'tap rounded-full border px-4 py-2 text-sm font-medium transition-colors',
                                    'border-brand bg-brand/10 text-brand-strong' => $repeat === 'fixed' && $frequency === $freqKey,
                                    'border-line bg-canvas text-ink hover:border-muted' => ! ($repeat === 'fixed' && $frequency === $freqKey),
                                ])>
                            {{ $freqMeta[0] }}
                        </button>
                    @endforeach
                </div>
            </div>

            <div class="flex justify-center pt-1">
                <button type="button" wire:click="setRepeat('fixed')" @click="$dispatch('close-sheet', 'entry-fixed')"
                        aria-label="Confirmar lançamento fixo"
                        class="tap grid size-13 place-items-center rounded-full bg-brand text-white shadow-lg shadow-emerald-900/20 hover:bg-brand-strong">
                    @svg('heroicon-m-check', 'size-6')
                </button>
            </div>
        </div>
    </x-ui.bottom-sheet>

    {{-- Sub-sheet: Parcelamento --}}
    <x-ui.bottom-sheet name="entry-installments" title="Parcelado em:" z-index="z-[60]">
        <div class="space-y-5">
            <div>
                <p class="mb-2 text-sm font-medium text-muted">Quantidade de parcelas</p>
                <div class="flex items-center justify-between rounded-2xl border border-line bg-canvas px-3 py-2">
                    <button type="button" wire:click="stepInstallments(-1)"
                            class="tap grid size-10 place-items-center rounded-full bg-card text-ink shadow-sm hover:bg-card-hover"
                            aria-label="Diminuir parcelas">
                        @svg('heroicon-m-minus', 'size-5')
                    </button>
                    <span class="text-xl font-bold tabular-nums">{{ max(2, $installments) }}x</span>
                    <button type="button" wire:click="stepInstallments(1)"
                            class="tap grid size-10 place-items-center rounded-full bg-brand/15 text-brand-strong hover:bg-brand/25"
                            aria-label="Aumentar parcelas">
                        @svg('heroicon-m-plus', 'size-5')
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-1 rounded-xl bg-canvas p-1 text-xs font-semibold">
                @foreach (['total' => 'Valor total', 'parcel' => 'Valor da parcela'] as $modeKey => $modeLabel)
                    <button type="button" wire:key="imode-{{ $modeKey }}" wire:click="$set('installment_mode', '{{ $modeKey }}')"
                            @class([
                                'tap rounded-lg py-2.5 text-center transition-colors',
                                'bg-card text-ink shadow-sm' => $installment_mode === $modeKey,
                                'text-muted hover:text-ink' => $installment_mode !== $modeKey,
                            ])>
                        {{ $modeLabel }}
                    </button>
                @endforeach
            </div>

            @if ($amount > 0 && $installments > 1)
                @php
                    $instTotal = $installment_mode === 'parcel' ? $amount * $installments : $amount;
                    $instParts = \App\Models\InstallmentPlan::split($instTotal, $installments);
                @endphp
                <p class="text-center text-sm text-muted">
                    {{ $installments }}x de <strong class="text-ink">{{ \App\Support\Money::format($instParts[1]) }}</strong>
                    @if ($instParts[0] !== $instParts[1]) (1ª de {{ \App\Support\Money::format($instParts[0]) }}) @endif
                    · total {{ \App\Support\Money::format($instTotal) }}
                </p>
            @endif

            <div class="flex justify-center pt-1">
                <button type="button" @click="$dispatch('close-sheet', 'entry-installments')"
                        aria-label="Confirmar parcelamento"
                        class="tap grid size-13 place-items-center rounded-full bg-brand text-white shadow-lg shadow-emerald-900/20 hover:bg-brand-strong">
                    @svg('heroicon-m-check', 'size-6')
                </button>
            </div>
        </div>
    </x-ui.bottom-sheet>
</div>
