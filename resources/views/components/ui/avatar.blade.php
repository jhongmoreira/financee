@props(['user'])
{{-- Iniciais por baixo; a foto cobre por cima e some se não carregar (nunca fica um círculo vazio). --}}
<span {{ $attributes->class('relative grid shrink-0 place-items-center overflow-hidden rounded-full bg-brand-soft font-semibold text-brand-strong') }}>
    {{ $user->initials() }}
    @if ($user->avatarUrl())
        <img src="{{ $user->avatarUrl() }}" alt="{{ $user->name }}" class="absolute inset-0 size-full object-cover" onerror="this.remove()">
    @endif
</span>
