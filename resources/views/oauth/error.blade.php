<x-layouts.guest title="Erro na autorização">
    <x-slot:subtitle>Não foi possível continuar a conexão OAuth com o cliente MCP.</x-slot:subtitle>

    <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">
        {{ $message }}
    </div>

    <div class="mt-6 text-center">
        <a href="{{ route('home') }}" class="text-sm font-medium text-brand-strong hover:underline">Voltar ao Financee</a>
    </div>
</x-layouts.guest>
