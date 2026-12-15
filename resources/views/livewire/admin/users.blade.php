<div>
    <x-ui.app-bar title="Usuários" :back="route('more')">
        <x-slot:actions>
            <a href="{{ route('admin.activity') }}" wire:navigate class="tap rounded-full px-3 py-1.5 text-sm font-semibold text-brand hover:bg-card">Histórico</a>
        </x-slot:actions>
    </x-ui.app-bar>

    <div class="mx-auto max-w-3xl space-y-4 px-4 pt-2">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="min-w-0 flex-1 text-sm text-muted">{{ $rows->count() }} conta(s). Aqui você gerencia o acesso; os dados financeiros de cada pessoa continuam visíveis só para ela.</p>
            <x-ui.button type="button" wire:click="openCreate" class="shrink-0">Novo usuário</x-ui.button>
        </div>

        <div class="grid grid-cols-1 gap-3">
            @foreach ($rows as $row)
                @php $u = $row['user']; @endphp
                <x-ui.card class="p-4" wire:key="u-{{ $u->id }}">
                    <div class="flex items-start gap-3">
                        <x-ui.avatar :user="$u" class="size-11 text-sm" />
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="truncate font-semibold">{{ $u->name }}</span>
                                @if ($u->is_admin) <span class="rounded-full bg-violet-100 px-2 py-0.5 text-[11px] font-semibold text-violet-700 dark:bg-violet-950 dark:text-violet-300">Admin</span> @endif
                                @if ($u->must_change_password) <span class="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-700 dark:bg-amber-950 dark:text-amber-300">Senha temporária</span> @endif
                                @if (! $u->is_active) <span class="rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-semibold text-rose-700 dark:bg-rose-950 dark:text-rose-300">Desativada</span> @endif
                            </p>
                            <p class="truncate text-sm text-muted">{{ $u->email }}</p>
                            <p class="mt-1 text-xs text-muted">
                                Desde {{ $u->created_at?->format('d/m/Y') }} ·
                                {{ $row['last_seen'] ? 'último acesso '.$row['last_seen']->locale('pt_BR')->diffForHumans() : 'sem acesso registrado' }} ·
                                {{ $row['transactions'] }} lançamento(s), {{ $row['accounts'] }} conta(s)
                            </p>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2 border-t border-line pt-3 text-sm">
                        <a href="{{ route('admin.activity', ['usuario' => $u->id]) }}" wire:navigate class="tap rounded-full border border-line px-3 py-1.5 font-medium hover:bg-card-hover">Ver histórico</a>
                        <button type="button" wire:click="sendReset({{ $u->id }})" wire:confirm="Enviar um link de redefinição de senha para {{ $u->email }}?" class="tap rounded-full border border-line px-3 py-1.5 font-medium hover:bg-card-hover">Enviar link de senha</button>
                        @if ($u->id !== $me)
                            <button type="button" wire:click="issueTemporaryPassword({{ $u->id }})" wire:confirm="Gerar uma senha temporária para {{ $u->email }}? A senha atual deixa de valer, a pessoa sai dos aparelhos e terá de criar uma nova no próximo acesso." class="tap rounded-full border border-line px-3 py-1.5 font-medium hover:bg-card-hover">Senha temporária</button>
                            <button type="button" wire:click="toggleActive({{ $u->id }})" @if ($u->is_active) wire:confirm="Desativar a conta de {{ $u->email }}? A pessoa sai de todos os aparelhos e não consegue mais entrar." @endif class="tap rounded-full border border-line px-3 py-1.5 font-medium hover:bg-card-hover">{{ $u->is_active ? 'Desativar' : 'Reativar' }}</button>
                            <button type="button" wire:click="askDelete({{ $u->id }})" class="tap rounded-full border border-rose-200 px-3 py-1.5 font-medium text-rose-600 hover:bg-rose-50 dark:border-rose-900 dark:text-rose-400 dark:hover:bg-rose-950">Excluir</button>
                        @endif
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    </div>

    <x-ui.bottom-sheet name="delete-user" title="Excluir conta">
        @if ($deletingUser)
            <form wire:submit="deleteUser" class="space-y-4">
                <p class="text-sm">Isso apaga <strong>a conta e todos os dados</strong> de {{ $deletingUser->name }} (lançamentos, contas, cartões, investimentos). Não dá para desfazer.</p>
                <p class="text-sm text-muted">Se a ideia é só impedir o acesso, use <strong>Desativar</strong>.</p>
                <x-ui.input label="Digite o e-mail {{ $deletingUser->email }} para confirmar" name="confirmEmail" wire:model="confirmEmail" autocomplete="off" />
                <x-ui.button variant="danger" class="w-full">Excluir definitivamente</x-ui.button>
            </form>
        @endif
    </x-ui.bottom-sheet>

    <x-ui.bottom-sheet name="create-user" title="Novo usuário">
        <form wire:submit="createUser" class="space-y-4">
            <x-ui.input label="Nome" name="newName" wire:model="newName" autocomplete="off" />
            <x-ui.input label="E-mail" name="newEmail" type="email" inputmode="email" wire:model="newEmail" autocomplete="off" />
            <x-ui.toggle label="Administrador" description="Acesso às telas de usuários e histórico." wire:model="newIsAdmin" />
            <p class="text-sm text-muted">Será gerada uma senha temporária. No primeiro acesso a pessoa escolhe a própria senha. A conta já vem com as categorias padrão e a Carteira.</p>
            <x-ui.button class="w-full">Cadastrar</x-ui.button>
        </form>
    </x-ui.bottom-sheet>

    <x-ui.bottom-sheet name="temp-password" title="Senha temporária">
        @if ($issued)
            @php
                $shareText = "Olá, {$issued['name']}! Sua conta no Financee está pronta.\n\nAcesse: ".url('/')."\nE-mail: {$issued['email']}\nSenha temporária: {$issued['password']}\n\nNo primeiro acesso você vai criar a sua própria senha.";
            @endphp
            <div class="space-y-4" x-data="{
                    copied: null,
                    async copy(text, what) {
                        try {
                            await navigator.clipboard.writeText(text);
                        } catch (e) {
                            // sem Clipboard API (http, navegador antigo): copia por um campo temporário
                            const area = Object.assign(document.createElement('textarea'), { value: text });
                            area.setAttribute('readonly', '');
                            area.style.cssText = 'position:fixed;opacity:0';
                            document.body.appendChild(area);
                            area.select();
                            document.execCommand('copy');
                            area.remove();
                        }
                        this.copied = what;
                        setTimeout(() => this.copied = null, 2000);
                    },
                }">
                <p class="text-sm">Conta de <strong>{{ $issued['name'] }}</strong> ({{ $issued['email'] }}). Anote ou envie agora: <strong>a senha não aparece de novo</strong>.</p>
                <div class="flex items-center justify-between gap-3 rounded-xl border border-line bg-card px-4 py-3">
                    <span class="font-mono text-2xl font-semibold tracking-wider select-all">{{ $issued['password'] }}</span>
                    <button type="button" x-on:click="copy(@js($issued['password']), 'password')" class="tap rounded-full border border-line px-3 py-1.5 text-sm font-medium hover:bg-card-hover" x-text="copied === 'password' ? 'Copiada!' : 'Copiar'">Copiar</button>
                </div>
                {{-- botão comum: o Blade não processa @js dentro de atributos de componente --}}
                <button type="button" x-on:click="copy(@js($shareText), 'message')" class="tap inline-flex w-full items-center justify-center gap-2 rounded-xl border border-line bg-card px-5 py-3 font-semibold text-ink hover:bg-card-hover" x-text="copied === 'message' ? 'Mensagem copiada!' : 'Copiar mensagem com o acesso'">Copiar mensagem com o acesso</button>
                <x-ui.button type="button" class="w-full" x-on:click="$wire.forgetIssued(); $dispatch('close-sheet', 'temp-password')">Pronto</x-ui.button>
            </div>
        @endif
    </x-ui.bottom-sheet>
</div>
