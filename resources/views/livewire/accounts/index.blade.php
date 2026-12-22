<div>
    <x-ui.app-bar title="Contas" :back="route('more')">
        <x-slot:actions>
            <x-ui.privacy-toggle />
            <button type="button" wire:click="create" class="tap rounded-full p-2 text-brand hover:bg-card" aria-label="Nova conta">
                @svg('heroicon-o-plus-circle', 'size-7')
            </button>
        </x-slot:actions>
    </x-ui.app-bar>

    <div class="space-y-4 px-4 pt-2">
        @if ($this->accounts->isEmpty())
            <x-ui.card>
                <x-ui.empty-state icon="building-library" title="Nenhuma conta cadastrada" description="Cadastre suas contas bancárias, poupança e carteira.">
                    <x-ui.button type="button" wire:click="create">@svg('heroicon-o-plus', 'size-5') Nova conta</x-ui.button>
                </x-ui.empty-state>
            </x-ui.card>
        @else
            <div class="space-y-3">
                @foreach ($this->accounts as $account)
                    @php
                        $accBalance = $account->balance();
                    @endphp
                    <x-ui.card wire:key="acc-{{ $account->id }}" @class(['overflow-hidden', 'opacity-60' => $account->archived_at])>
                        <button type="button" @if (! $reordering) wire:click="edit({{ $account->id }})" @endif
                                class="tap flex w-full items-center gap-3 px-4 py-3.5 text-left hover:bg-card-hover">
                            @if ($account->institution && $account->institution->type !== 'other')
                                <x-ui.badge-avatar :color="$account->color" :text="$account->institution->short" class="size-10 shrink-0" />
                            @else
                                <x-ui.badge-avatar :color="$account->color" :icon="$account->typeIcon()" class="size-10 shrink-0" />
                            @endif
                            <span class="min-w-0 flex-1 leading-tight">
                                <span class="block truncate font-semibold text-ink">{{ $account->name }}</span>
                                <span class="mt-0.5 block truncate text-xs text-muted">
                                    {{ $account->typeLabel() }}
                                    @if ($account->category) · {{ $account->category->name }} @endif
                                    @if ($account->archived_at) · Arquivada @elseif (! $account->include_in_total) · Fora do total @endif
                                </span>
                            </span>
                            @if ($reordering && ! $account->archived_at)
                                <span class="flex shrink-0 gap-1" x-on:click.stop>
                                    <span role="button" wire:click="move({{ $account->id }}, -1)" class="tap rounded-lg p-1.5 text-muted hover:bg-canvas" aria-label="Subir {{ $account->name }}">@svg('heroicon-m-chevron-up', 'size-5')</span>
                                    <span role="button" wire:click="move({{ $account->id }}, 1)" class="tap rounded-lg p-1.5 text-muted hover:bg-canvas" aria-label="Descer {{ $account->name }}">@svg('heroicon-m-chevron-down', 'size-5')</span>
                                </span>
                            @else
                                @svg('heroicon-o-chevron-right', 'size-5 shrink-0 text-brand')
                            @endif
                        </button>

                        <div class="flex items-center justify-between border-t border-line px-4 py-2.5">
                            <div class="flex items-center gap-2 text-sm">
                                <span class="text-muted">Saldo atual</span>
                                <x-ui.money :value="$accBalance" @class(['font-semibold', 'text-expense' => $accBalance < 0, 'text-sky-600 dark:text-sky-400' => $accBalance >= 0]) />
                            </div>
                            <button type="button" wire:click="openQuickAdjust({{ $account->id }})"
                                    class="tap -mr-1.5 rounded-full p-1.5 text-muted hover:bg-canvas hover:text-ink"
                                    aria-label="Ajustar saldo de {{ $account->name }}" title="Ajustar saldo">
                                @svg('heroicon-o-pencil', 'size-4')
                            </button>
                        </div>
                    </x-ui.card>
                @endforeach
            </div>
        @endif

        <div class="flex items-center justify-center gap-5 pt-1 text-sm text-muted">
            <label class="flex cursor-pointer items-center gap-2">
                <input type="checkbox" wire:model.live="showArchived" class="size-4 rounded accent-emerald-600"> Mostrar arquivadas
            </label>
            @if ($this->accounts->count() > 1)
                <button type="button" wire:click="$toggle('reordering')" class="font-medium text-brand">{{ $reordering ? 'Concluir' : 'Reordenar' }}</button>
            @endif
        </div>

        <x-ui.card class="overflow-hidden" x-data>
            <x-ui.list-item icon="tag" icon-class="bg-amber-100 text-amber-600 dark:bg-amber-950 dark:text-amber-300"
                label="Categorias de contas" description="Ex.: Reserva de emergência. Use para filtrar o saldo no Início."
                :badge="$accountCategories->count() ?: null" @click="$dispatch('open-sheet', 'account-categories')" :chevron="true" />
        </x-ui.card>
    </div>

    {{-- Modal rápido de ajuste de saldo (estilo Organizze) --}}
    <x-ui.bottom-sheet name="quick-adjust-balance" :bare="true">
        <form wire:submit="adjustBalance" class="p-5 pb-6">
            <div class="mb-5 flex items-center justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    @if ($adjusting)
                        @if ($adjusting->institution && $adjusting->institution->type !== 'other')
                            <x-ui.badge-avatar :color="$adjusting->color" :text="$adjusting->institution->short" class="size-10 shrink-0" />
                        @else
                            <x-ui.badge-avatar :color="$adjusting->color" :icon="$adjusting->typeIcon()" class="size-10 shrink-0" />
                        @endif
                        <div class="min-w-0 leading-tight">
                            <p class="truncate font-semibold">{{ $adjusting->name }}</p>
                            <p class="truncate text-xs text-muted">{{ $adjusting->typeLabel() }}</p>
                        </div>
                    @endif
                </div>
                <button type="button" @click="$dispatch('close-sheet', 'quick-adjust-balance')" class="tap -mr-2 rounded-full p-2 text-muted hover:bg-card-hover" aria-label="Fechar">
                    @svg('heroicon-o-x-mark', 'size-5')
                </button>
            </div>

            <x-ui.money-input label="Defina o novo saldo da sua conta" name="real_balance" wire:model="real_balance" allow-negative />

            <x-ui.button class="mt-5 w-full">Salvar</x-ui.button>
        </form>
    </x-ui.bottom-sheet>

    {{-- Categorias de contas --}}
    <x-ui.bottom-sheet name="account-categories" title="Categorias de contas">
        <div class="space-y-4">
            @if ($accountCategories->isEmpty())
                <p class="text-sm text-muted">Crie categorias como “Reserva de emergência” ou “Dia a dia”, escolha a categoria ao editar cada conta e filtre o saldo da tela inicial por elas.</p>
            @else
                <div class="divide-y divide-line overflow-hidden rounded-2xl border border-line">
                    @foreach ($accountCategories as $accountCategory)
                        <div wire:key="acc-cat-{{ $accountCategory->id }}" @class(['flex items-center gap-1 py-1.5 pl-4 pr-1.5', 'bg-brand-soft' => $categoryEditingId === $accountCategory->id])>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ $accountCategory->name }}</span>
                                <span class="block text-sm text-muted">{{ $accountCategory->accounts_count }} {{ $accountCategory->accounts_count === 1 ? 'conta' : 'contas' }}</span>
                            </span>
                            <button type="button" wire:click="editCategory({{ $accountCategory->id }})" class="tap rounded-full p-2 text-muted hover:bg-card-hover" aria-label="Renomear {{ $accountCategory->name }}">
                                @svg('heroicon-o-pencil-square', 'size-5')
                            </button>
                            <button type="button" wire:click="deleteCategory({{ $accountCategory->id }})" class="tap rounded-full p-2 text-rose-600 hover:bg-card-hover dark:text-rose-400" aria-label="Excluir {{ $accountCategory->name }}"
                                    wire:confirm="Excluir a categoria “{{ $accountCategory->name }}”? As contas continuam existindo, só ficam sem categoria.">
                                @svg('heroicon-o-trash', 'size-5')
                            </button>
                        </div>
                    @endforeach
                </div>
            @endif

            <form wire:submit="saveCategory" class="space-y-3">
                <x-ui.input :label="$categoryEditingId ? 'Renomear categoria' : 'Nova categoria'" name="categoryName" wire:model="categoryName" placeholder="Ex.: Reserva de emergência" maxlength="40" />
                <div class="flex gap-3">
                    @if ($categoryEditingId)
                        <x-ui.button type="button" variant="secondary" class="flex-1" wire:click="cancelCategoryEdit">Cancelar</x-ui.button>
                    @endif
                    <x-ui.button class="flex-1">{{ $categoryEditingId ? 'Salvar' : 'Adicionar' }}</x-ui.button>
                </div>
            </form>
        </div>
    </x-ui.bottom-sheet>

    {{-- Formulário de editar/criar conta (estilo Organizze + extras do Financee) --}}
    <x-ui.bottom-sheet name="account-form" :bare="true">
        <div class="sticky top-0 z-10 flex items-center justify-between border-b border-line bg-card px-5 py-3.5">
            <h2 class="text-lg font-semibold">{{ $editingId ? 'Editar conta' : 'Nova conta' }}</h2>
            <div class="flex items-center gap-1">
                @if ($editing)
                    <button type="button" wire:click="toggleArchive"
                            class="tap rounded-full p-2 text-muted hover:bg-canvas hover:text-ink"
                            title="{{ $editing->archived_at ? 'Reativar conta' : 'Arquivar conta' }}"
                            aria-label="{{ $editing->archived_at ? 'Reativar conta' : 'Arquivar conta' }}">
                        @svg($editing->archived_at ? 'heroicon-o-arrow-uturn-up' : 'heroicon-o-archive-box-arrow-down', 'size-5')
                    </button>
                @endif
                <button type="button" @click="$dispatch('close-sheet', 'account-form')" class="tap -mr-2 rounded-full p-2 text-muted hover:bg-canvas" aria-label="Fechar">
                    @svg('heroicon-o-x-mark', 'size-5')
                </button>
            </div>
        </div>

        <form wire:submit="save" class="space-y-4 p-5 pb-6">
            <x-ui.input label="Nome da conta" name="name" wire:model="name" placeholder="Ex.: Nubank, Carteira" maxlength="60" />
            <x-ui.select label="Instituição" name="institution_id" wire:model.live="institution_id" :options="$institutions" placeholder="Nenhuma / dinheiro" />

            <div class="grid grid-cols-2 gap-3">
                <x-ui.select label="Tipo" name="type" wire:model="type" :options="collect(\App\Models\Account::TYPES)->map(fn ($t) => $t[0])->all()" />
                <x-ui.select label="Categoria" name="account_category_id" wire:model="account_category_id" :options="$accountCategories->pluck('name', 'id')->all()" placeholder="Sem categoria" />
            </div>

            <x-ui.money-input :label="$editingId ? 'Saldo inicial' : 'Saldo da conta'" name="initial_balance" wire:model="initial_balance" allow-negative
                hint="Use − para conta no negativo (cheque especial)." />
            <x-ui.color-picker wire:model="color" />
            <x-ui.toggle label="Incluir no saldo geral" description="Desligue para contas que não quer somar no total." wire:model="include_in_total" />

            <button type="submit" class="tap w-full rounded-xl border border-brand px-4 py-3 font-semibold text-brand hover:bg-brand/10">
                {{ $editingId ? 'Salvar alterações' : 'Criar conta' }}
            </button>

            @if ($editing)
                <x-ui.button :href="route('transactions', ['conta' => $editing->id])" variant="ghost" class="w-full" wire:navigate>
                    @svg('heroicon-o-list-bullet', 'size-5') Ver lançamentos desta conta
                </x-ui.button>

                <button type="button" wire:click="delete" wire:confirm="Excluir a conta “{{ $editing->name }}”? Esta ação não pode ser desfeita."
                        class="tap w-full rounded-xl py-2.5 text-sm font-medium text-rose-600 hover:bg-rose-500/10 dark:text-rose-400">
                    Excluir conta
                </button>
            @endif
        </form>
    </x-ui.bottom-sheet>
</div>
