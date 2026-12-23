<x-layouts.guest title="Autorizar acesso (MCP)">
    <x-slot:subtitle>
        <strong>{{ $client->name }}</strong> quer acessar seus dados no Financee como <strong>{{ $user->email }}</strong>. Por padrão, apenas leitura é selecionada.
    </x-slot:subtitle>

    <form method="POST" action="{{ route('oauth.authorize.approve') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="client_id" value="{{ $client->client_id }}">
        <input type="hidden" name="redirect_uri" value="{{ $redirectUri }}">
        <input type="hidden" name="state" value="{{ $state }}">
        <input type="hidden" name="code_challenge" value="{{ $codeChallenge }}">
        <input type="hidden" name="code_challenge_method" value="{{ $codeChallengeMethod }}">
        <input type="hidden" name="resource" value="{{ $resource }}">

        <div class="space-y-2">
            <p class="text-sm font-medium">Módulos de leitura</p>
            <div class="max-h-56 space-y-1.5 overflow-y-auto pr-1">
                @foreach ($scopeOptions as $scopeKey => $scopeMeta)
                    <label class="flex cursor-pointer items-start gap-2.5 rounded-xl border border-line bg-card px-3 py-2 text-sm hover:bg-card-hover">
                        <input type="checkbox" name="scopes[]" value="{{ $scopeKey }}"
                               @checked(in_array($scopeKey, old('scopes', array_keys($scopeOptions)), true))
                               class="mt-0.5 size-4 rounded border-line text-brand focus:ring-brand">
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ $scopeMeta['label'] }}</span>
                            <span class="block text-xs text-muted">{{ $scopeMeta['description'] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            @error('scopes')
                <p class="text-sm text-rose-600 dark:text-rose-400">{{ $message }}</p>
            @enderror
        </div>

        <div class="space-y-2 rounded-xl border border-amber-200 bg-amber-50/50 p-3 dark:border-amber-900/60 dark:bg-amber-950/20">
            <div>
                <p class="text-sm font-medium text-amber-950 dark:text-amber-200">Permissões de escrita (opcional)</p>
                <p class="text-xs text-amber-900/80 dark:text-amber-300/80">Desmarcadas por padrão. Nenhuma permissão permite excluir registros.</p>
            </div>
            <div class="space-y-1.5">
                @foreach ($writeScopeOptions as $writeKey => $writeMeta)
                    <label class="flex cursor-pointer items-start gap-2.5 rounded-lg border border-amber-200/80 bg-card px-3 py-2 text-sm hover:bg-card-hover dark:border-amber-900/60">
                        <input type="checkbox" name="scopes[]" value="{{ $writeKey }}"
                               @checked(in_array($writeKey, old('scopes', []), true))
                               class="mt-0.5 size-4 rounded border-line text-amber-600 focus:ring-amber-500">
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ $writeMeta['label'] }}</span>
                            <span class="block text-xs text-muted">{{ $writeMeta['description'] }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
            <div class="grid grid-cols-1 gap-2 pt-1 sm:grid-cols-2">
                <x-ui.select label="Limite por operação" name="max_write_amount_cents" :options="$writeAmountOptions" :selected="old('max_write_amount_cents', '500000')" />
                <x-ui.select label="Limite diário" name="max_writes_per_day" :options="$writeDailyOptions" :selected="old('max_writes_per_day', '20')" />
            </div>
        </div>

        <x-ui.select label="Limite de histórico" name="max_history_months" :options="$historyOptions" />

        <label class="flex cursor-pointer items-center justify-between gap-3 rounded-xl border border-line bg-card px-3 py-2.5 text-sm">
            <span>
                <span class="block font-medium">Ocultar notas dos lançamentos</span>
                <span class="block text-xs text-muted">Não envia observações pessoais.</span>
            </span>
            <input type="checkbox" name="hide_notes" value="1" @checked(old('hide_notes')) class="size-4 rounded border-line text-brand focus:ring-brand">
        </label>

        <div>
            <label for="f-instructions" class="mb-1.5 block text-sm font-medium">Instruções personalizadas (opcional)</label>
            <textarea id="f-instructions" name="instructions" rows="2" maxlength="1000"
                      placeholder="Ex.: Minha meta é economizar R$ 2.000 por mês."
                      class="block w-full rounded-xl border border-line bg-card px-3 py-2.5 text-sm text-ink placeholder:text-muted/70 outline-none transition focus:border-brand focus:ring-4 focus:ring-brand/15">{{ old('instructions') }}</textarea>
            @error('instructions')
                <p class="mt-1 text-sm text-rose-600 dark:text-rose-400">{{ $message }}</p>
            @enderror
        </div>

        <div class="space-y-2 pt-1">
            <x-ui.button type="submit" name="decision" value="approve" class="w-full">Autorizar acesso</x-ui.button>
            <button type="submit" name="decision" value="deny" class="tap block w-full rounded-xl border border-line bg-card px-4 py-3 text-sm font-medium text-muted hover:bg-card-hover hover:text-ink">
                Recusar
            </button>
        </div>

        <p class="text-center text-xs text-muted">
            Você pode ajustar ou revogar este acesso quando quiser em <strong>Mais → Acesso para IA (MCP)</strong>.
        </p>
    </form>
</x-layouts.guest>
