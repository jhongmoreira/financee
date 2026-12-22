<div>
    <x-ui.app-bar title="Cartões de crédito" :back="route('more')">
        <x-slot:actions>
            <x-ui.privacy-toggle />
            <button type="button" wire:click="create" class="tap rounded-full p-2 text-brand hover:bg-card" aria-label="Novo cartão">
                @svg('heroicon-o-plus-circle', 'size-7')
            </button>
        </x-slot:actions>
    </x-ui.app-bar>

    <div class="space-y-3 px-4 pt-2">
        @forelse ($this->cards as $card)
            @php
                $invoice = $current[$card->id];
                $sum = $summaries[$invoice->id];
                $used = $card->usedLimit();
                $available = $card->availableLimit();
                $pct = $card->limit > 0 ? min(100, round($used / $card->limit * 100)) : 0;
            @endphp
            <x-ui.card wire:key="card-{{ $card->id }}" @class(['relative overflow-hidden', 'opacity-60 grayscale' => $card->archived_at])>
                <a href="{{ route('cards.invoice', $card) }}" wire:navigate class="tap block p-4">
                    <div class="flex items-center gap-3 pr-14">
                        <x-ui.badge-avatar :color="$card->color" icon="credit-card" class="size-10 shrink-0 rounded-xl" />
                        <div class="min-w-0 flex-1 leading-tight">
                            <p class="truncate font-semibold text-ink">{{ $card->name }}</p>
                            <p class="mt-0.5 truncate text-xs text-muted">
                                Fecha dia {{ $card->closing_day }} - Vence dia {{ $card->due_day }}{{ $card->archived_at ? ' · Arquivado' : '' }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 h-1.5 w-full overflow-hidden rounded-full bg-canvas">
                        <div @class(['h-full rounded-full transition-all', 'bg-expense' => $pct >= 90, 'bg-brand' => $pct < 90]) style="width: {{ $pct }}%"></div>
                    </div>

                    <div class="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <div class="min-w-0">
                            <p class="text-xs text-muted">Fatura atual</p>
                            <x-ui.money :value="$sum['total'] > 0 ? -$sum['total'] : 0" @class(['mt-0.5 block truncate font-semibold', 'text-expense' => $sum['total'] > 0]) />
                        </div>
                        <div class="min-w-0 text-right">
                            <p class="text-xs text-muted">Disponível</p>
                            <x-ui.money :value="$available" class="mt-0.5 block truncate font-semibold" />
                        </div>
                    </div>
                </a>

                @if ($reordering && ! $card->archived_at)
                    <div class="absolute right-3 top-3 flex gap-1">
                        <button type="button" wire:click="move({{ $card->id }}, -1)" class="tap rounded-lg p-1.5 text-muted hover:bg-canvas" aria-label="Subir {{ $card->name }}">@svg('heroicon-m-chevron-up', 'size-5')</button>
                        <button type="button" wire:click="move({{ $card->id }}, 1)" class="tap rounded-lg p-1.5 text-muted hover:bg-canvas" aria-label="Descer {{ $card->name }}">@svg('heroicon-m-chevron-down', 'size-5')</button>
                    </div>
                @else
                    <button type="button" wire:click="edit({{ $card->id }})"
                            class="tap absolute right-3 top-3 rounded-full p-2 text-muted hover:bg-canvas hover:text-ink"
                            aria-label="Editar {{ $card->name }}" title="Editar cartão">
                        @svg('heroicon-o-pencil', 'size-4')
                    </button>
                @endif
            </x-ui.card>
        @empty
            <x-ui.card>
                <x-ui.empty-state icon="credit-card" title="Nenhum cartão cadastrado" description="Cadastre seus cartões para acompanhar faturas, limites e parcelas.">
                    <x-ui.button type="button" wire:click="create">@svg('heroicon-o-plus', 'size-5') Novo cartão</x-ui.button>
                </x-ui.empty-state>
            </x-ui.card>
        @endforelse

        <div class="flex items-center justify-center gap-5 pt-2 text-sm text-muted">
            <label class="flex cursor-pointer items-center gap-2">
                <input type="checkbox" wire:model.live="showArchived" class="size-4 rounded accent-emerald-600"> Mostrar arquivados
            </label>
            @if ($this->cards->count() > 1)
                <button type="button" wire:click="$toggle('reordering')" class="font-medium text-brand">{{ $reordering ? 'Concluir' : 'Reordenar' }}</button>
            @endif
        </div>
    </div>

    {{-- Formulário de editar/criar cartão (estilo Organizze + extras do Financee) --}}
    <x-ui.bottom-sheet name="card-form" :bare="true">
        <div class="sticky top-0 z-10 flex items-center justify-between border-b border-line bg-card px-5 py-3.5">
            <h2 class="text-lg font-semibold">{{ $editingId ? 'Editar cartão de crédito' : 'Novo cartão' }}</h2>
            <div class="flex items-center gap-1">
                @if ($editing)
                    <button type="button" wire:click="toggleArchive"
                            class="tap rounded-full p-2 text-muted hover:bg-canvas hover:text-ink"
                            title="{{ $editing->archived_at ? 'Reativar cartão' : 'Arquivar cartão' }}"
                            aria-label="{{ $editing->archived_at ? 'Reativar cartão' : 'Arquivar cartão' }}">
                        @svg($editing->archived_at ? 'heroicon-o-arrow-uturn-up' : 'heroicon-o-archive-box-arrow-down', 'size-5')
                    </button>
                @endif
                <button type="button" @click="$dispatch('close-sheet', 'card-form')" class="tap -mr-2 rounded-full p-2 text-muted hover:bg-canvas" aria-label="Fechar">
                    @svg('heroicon-o-x-mark', 'size-5')
                </button>
            </div>
        </div>

        <form wire:submit="save" class="space-y-4 p-5 pb-6">
            <x-ui.input label="Nome do cartão" name="name" wire:model="name" placeholder="Ex.: Nubank Ultravioleta" maxlength="60" />
            <x-ui.select label="Banco emissor" name="institution_id" wire:model.live="institution_id" :options="$institutions" placeholder="Selecione" />
            <x-ui.money-input label="Limite do cartão" name="limit" wire:model="limit" />

            <div class="grid grid-cols-2 gap-3">
                <x-ui.select label="Fechamento" name="closing_day" wire:model="closing_day" :options="$days" />
                <x-ui.select label="Vencimento" name="due_day" wire:model="due_day" :options="$days" />
            </div>

            <div class="grid grid-cols-2 gap-3">
                <x-ui.select label="Conta de pagamento" name="payment_account_id" wire:model="payment_account_id" :options="$accounts" placeholder="Escolher na hora" />
                <x-ui.select label="Bandeira" name="brand" wire:model="brand" :options="\App\Models\CreditCard::BRANDS" />
            </div>

            <x-ui.color-picker wire:model="color" />

            <button type="submit" class="tap w-full rounded-xl border border-brand px-4 py-3 font-semibold text-brand hover:bg-brand/10">
                {{ $editingId ? 'Salvar alterações' : 'Criar cartão' }}
            </button>

            @if ($editing)
                <button type="button" wire:click="delete" wire:confirm="Excluir o cartão “{{ $editing->name }}”? Esta ação não pode ser desfeita."
                        class="tap w-full rounded-xl py-2.5 text-sm font-medium text-rose-600 hover:bg-rose-500/10 dark:text-rose-400">
                    Excluir cartão
                </button>
            @endif
        </form>
    </x-ui.bottom-sheet>
</div>
