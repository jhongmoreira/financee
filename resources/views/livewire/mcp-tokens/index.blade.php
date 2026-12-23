<div>
    <x-ui.app-bar title="Acesso para IA (MCP)" :back="route('more')">
        <x-slot:actions>
            <button type="button" wire:click="create" class="tap grid size-10 place-items-center rounded-full text-brand-strong hover:bg-brand-soft" aria-label="Novo token">
                @svg('heroicon-o-plus', 'size-6')
            </button>
        </x-slot:actions>
    </x-ui.app-bar>

    <div class="space-y-6 pb-8 pt-2">
        <div class="px-4">
            <x-ui.card class="space-y-2 p-4">
                <div class="flex items-start gap-3">
                    <span class="grid size-9 shrink-0 place-items-center rounded-full bg-indigo-100 text-indigo-600 dark:bg-indigo-950 dark:text-indigo-300">
                        @svg('heroicon-o-sparkles', 'size-5')
                    </span>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="font-semibold">Conecte Muse, Gemini, Claude ou outros clientes MCP</p>
                        <p class="mt-0.5 text-muted">Por padrão o acesso é <strong>somente leitura</strong>. Você pode liberar <strong>escrita limitada</strong> (sem exclusões) por token via <strong>OAuth 2.1</strong> ou <strong>Bearer Token</strong>.</p>
                    </div>
                </div>
                <div class="rounded-xl bg-surface px-3 py-2 text-xs">
                    <span class="block text-muted">URL do servidor MCP</span>
                    <code class="mt-0.5 block break-all font-mono font-medium">{{ $endpoint }}</code>
                </div>
            </x-ui.card>
        </div>

        @if ($createdPlainToken)
            <div class="px-4" x-data="{ copiedToken: false, copiedJson: false }">
                <x-ui.card class="space-y-3 border-emerald-300 bg-emerald-50/70 p-4 dark:border-emerald-800 dark:bg-emerald-950/30">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="text-sm font-semibold text-emerald-900 dark:text-emerald-200">Token criado: {{ $createdTokenName }}</p>
                            <p class="text-xs text-emerald-800 dark:text-emerald-300">Copie agora. Por segurança, o token completo não será mostrado novamente.</p>
                        </div>
                        <button type="button" wire:click="dismissReveal" class="tap rounded-full p-1 text-emerald-800 hover:bg-emerald-100 dark:text-emerald-300 dark:hover:bg-emerald-900" aria-label="Fechar aviso">
                            @svg('heroicon-o-x-mark', 'size-5')
                        </button>
                    </div>

                    <div class="flex items-center gap-2 rounded-xl border border-emerald-200 bg-card px-3 py-2 dark:border-emerald-800">
                        <code class="min-w-0 flex-1 break-all font-mono text-xs">{{ $createdPlainToken }}</code>
                        <button type="button"
                                @click="navigator.clipboard.writeText(@js($createdPlainToken)); copiedToken = true; setTimeout(() => copiedToken = false, 2000)"
                                class="tap shrink-0 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-700">
                            <span x-show="! copiedToken">Copiar</span>
                            <span x-show="copiedToken" x-cloak>Copiado!</span>
                        </button>
                    </div>

                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-medium text-emerald-900 dark:text-emerald-200">Configuração pronta (Claude Code, Gemini CLI, Muse, Cursor)</span>
                            <button type="button"
                                    @click="navigator.clipboard.writeText(@js($configSnippet)); copiedJson = true; setTimeout(() => copiedJson = false, 2000)"
                                    class="tap text-xs font-medium text-emerald-700 underline dark:text-emerald-300">
                                <span x-show="! copiedJson">Copiar JSON</span>
                                <span x-show="copiedJson" x-cloak>Copiado!</span>
                            </button>
                        </div>
                        <pre class="overflow-x-auto rounded-xl border border-emerald-200 bg-card p-3 font-mono text-[11px] leading-relaxed dark:border-emerald-800">{{ $configSnippet }}</pre>
                        <p class="text-[11px] text-emerald-800/90 dark:text-emerald-300/90">Clientes que só aceitam stdio podem usar <code>npx mcp-remote {{ $endpoint }} --header "Authorization: Bearer SEU_TOKEN"</code>.</p>
                    </div>
                </x-ui.card>
            </div>
        @endif

        <x-ui.section title="Tokens ativos">
            @if ($tokens->isEmpty())
                <x-ui.empty-state icon="key" title="Nenhum token criado" description="Crie seu primeiro token para consultar suas finanças pela sua IA favorita.">
                    <x-ui.button wire:click="create" class="mt-4">
                        @svg('heroicon-o-plus', 'size-5')
                        Novo token
                    </x-ui.button>
                </x-ui.empty-state>
            @else
                <div class="space-y-3">
                    @foreach ($tokens as $tokenItem)
                        <x-ui.card wire:key="mcp-token-{{ $tokenItem->id }}" class="space-y-3 p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <p class="truncate font-semibold">{{ $tokenItem->name }}</p>
                                        @if ($tokenItem->oauth_client_id)
                                            <span class="shrink-0 rounded-full bg-indigo-100 px-2 py-0.5 text-[10px] font-semibold text-indigo-700 dark:bg-indigo-950 dark:text-indigo-300">OAuth</span>
                                        @endif
                                    </div>
                                    <p class="font-mono text-xs text-muted">{{ $tokenItem->token_prefix }}…</p>
                                </div>
                                <div class="flex shrink-0 items-center gap-1">
                                    <button type="button" wire:click="edit({{ $tokenItem->id }})" class="tap rounded-lg px-2.5 py-1.5 text-xs font-medium text-brand-strong hover:bg-brand-soft">
                                        Editar
                                    </button>
                                    <button type="button"
                                            wire:click="revoke({{ $tokenItem->id }})"
                                            wire:confirm="Revogar o token “{{ $tokenItem->name }}”? Clientes usando este token perderão o acesso imediatamente."
                                            class="tap rounded-lg px-2.5 py-1.5 text-xs font-medium text-rose-600 hover:bg-rose-50 dark:text-rose-400 dark:hover:bg-rose-950/40">
                                        Revogar
                                    </button>
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($tokenItem->scopes ?? [] as $scopeKey)
                                    @if (isset($writeScopeOptions[$scopeKey]))
                                        <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">
                                            {{ $writeScopeOptions[$scopeKey]['label'] }}
                                        </span>
                                    @else
                                        <span class="rounded-full bg-surface px-2.5 py-0.5 text-[11px] font-medium text-muted">
                                            {{ $scopeOptions[$scopeKey]['label'] ?? $scopeKey }}
                                        </span>
                                    @endif
                                @endforeach
                            </div>

                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted">
                                <span>
                                    Período: {{ $tokenItem->max_history_months ? 'últimos '.$tokenItem->max_history_months.' meses' : 'todo o histórico' }}
                                </span>
                                @if ($tokenItem->hasAnyWriteScope())
                                    <span class="text-amber-700 dark:text-amber-300">
                                        Escrita: {{ $tokenItem->writes_today_count }}/{{ $tokenItem->effectiveMaxWritesPerDay() }} hoje · máx. {{ \App\Support\Money::format($tokenItem->effectiveMaxWriteAmountCents()) }}
                                    </span>
                                @else
                                    <span>Somente leitura</span>
                                @endif
                                @if ($tokenItem->hide_notes)
                                    <span>Notas ocultas</span>
                                @endif
                                @if ($tokenItem->instructions)
                                    <span>Com instruções</span>
                                @endif
                                <span>
                                    Último uso: {{ $tokenItem->last_used_at ? $tokenItem->last_used_at->diffForHumans() : 'nunca' }}
                                </span>
                            </div>
                        </x-ui.card>
                    @endforeach
                </div>
            @endif
        </x-ui.section>
    </div>

    <x-ui.bottom-sheet name="mcp-token-form" :title="$editingId ? 'Editar token MCP' : 'Novo token MCP'">
        <form wire:submit="save" class="space-y-5">
            <x-ui.input label="Nome do token" name="name" wire:model="name" placeholder="Ex.: Claude Code, Gemini, Muse" />

            <div class="space-y-2">
                <p class="text-sm font-medium">Módulos de leitura</p>
                <div class="space-y-2">
                    @foreach ($scopeOptions as $scopeKey => $scopeMeta)
                        <label wire:key="scope-{{ $scopeKey }}" class="flex cursor-pointer items-start gap-3 rounded-xl border border-line px-3 py-2.5 hover:bg-card-hover">
                            <input type="checkbox" wire:model="selectedScopes" value="{{ $scopeKey }}" class="mt-0.5 size-4 rounded border-line text-brand focus:ring-brand">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium">{{ $scopeMeta['label'] }}</span>
                                <span class="block text-xs text-muted">{{ $scopeMeta['description'] }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('selectedScopes')
                    <p class="text-sm text-rose-600 dark:text-rose-400">{{ $message }}</p>
                @enderror
            </div>

            <div class="space-y-3 rounded-xl border border-amber-200 bg-amber-50/50 p-3.5 dark:border-amber-900/60 dark:bg-amber-950/20">
                <div>
                    <p class="text-sm font-medium text-amber-950 dark:text-amber-200">Permissões de escrita (opcional)</p>
                    <p class="text-xs text-amber-900/80 dark:text-amber-300/80">Desmarcadas por padrão para manter o acesso somente leitura. Exclusões definitivas não são permitidas via MCP.</p>
                </div>
                <div class="space-y-2">
                    @foreach ($writeScopeOptions as $writeKey => $writeMeta)
                        <label wire:key="scope-{{ $writeKey }}" class="flex cursor-pointer items-start gap-3 rounded-xl border border-amber-200/80 bg-card px-3 py-2.5 hover:bg-card-hover dark:border-amber-900/60">
                            <input type="checkbox" wire:model="selectedScopes" value="{{ $writeKey }}" class="mt-0.5 size-4 rounded border-line text-amber-600 focus:ring-amber-500">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium">{{ $writeMeta['label'] }}</span>
                                <span class="block text-xs text-muted">{{ $writeMeta['description'] }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                <div class="grid grid-cols-1 gap-3 pt-1 sm:grid-cols-2">
                    <x-ui.select label="Limite por operação" name="maxWriteAmountCents" wire:model="maxWriteAmountCents" :options="$writeAmountOptions" />
                    <x-ui.select label="Limite diário" name="maxWritesPerDay" wire:model="maxWritesPerDay" :options="$writeDailyOptions" />
                </div>
            </div>

            <x-ui.select label="Limite de histórico" name="maxHistoryMonths" wire:model="maxHistoryMonths" :options="$historyOptions" />

            <x-ui.toggle label="Ocultar notas dos lançamentos" description="Evita enviar observações pessoais junto com as transações." wire:model="hideNotes" />

            <div>
                <label for="f-instructions" class="mb-1.5 block text-sm font-medium">Instruções personalizadas (opcional)</label>
                <textarea id="f-instructions" wire:model="instructions" rows="3" maxlength="1000"
                          placeholder="Ex.: Minha meta é economizar R$ 2.000 por mês. Sempre destaque gastos acima da média."
                          class="block w-full rounded-xl border border-line bg-card px-4 py-3 text-sm text-ink placeholder:text-muted/70 outline-none transition focus:border-brand focus:ring-4 focus:ring-brand/15"></textarea>
                @error('instructions')
                    <p class="mt-1.5 text-sm text-rose-600 dark:text-rose-400">{{ $message }}</p>
                @else
                    <p class="mt-1.5 text-xs text-muted">Enviadas ao cliente MCP no início da sessão (máx. 1.000 caracteres).</p>
                @enderror
            </div>

            <x-ui.button type="submit" class="w-full">
                {{ $editingId ? 'Salvar alterações' : 'Gerar token' }}
            </x-ui.button>
        </form>
    </x-ui.bottom-sheet>
</div>
