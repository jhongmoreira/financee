<x-layouts.guest title="Criar sua senha">
    <x-slot:subtitle>Olá, {{ $user->firstName() }}! Sua conta foi criada com uma senha temporária. Escolha agora a sua senha para continuar.</x-slot:subtitle>

    <form method="POST" action="{{ route('password.change.update') }}" class="space-y-4">
        @csrf
        <input type="email" name="email" value="{{ $user->email }}" autocomplete="username" class="hidden" readonly>
        <x-ui.input label="Nova senha" name="password" type="password" autocomplete="new-password" hint="Mínimo de 8 caracteres." required autofocus />
        <x-ui.input label="Confirmar nova senha" name="password_confirmation" type="password" autocomplete="new-password" required />
        <x-ui.button class="w-full">Salvar e entrar</x-ui.button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-6 text-center">
        @csrf
        <button type="submit" class="text-sm font-medium text-muted hover:text-ink">Sair</button>
    </form>
</x-layouts.guest>
