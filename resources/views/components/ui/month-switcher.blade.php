@props(['label', 'prev' => null, 'next' => null])
@if ($prev !== null && $next !== null)
    <div class="grid grid-cols-[auto_1fr_auto_1fr_auto] items-center gap-1 px-2 pb-2.5">
        <button type="button" wire:click="previousMonth" class="tap rounded-full p-2 text-muted hover:bg-card" aria-label="Mês anterior">
            @svg('heroicon-o-chevron-left', 'size-5')
        </button>
        <button type="button" wire:click="previousMonth" class="tap truncate text-center text-sm font-medium text-muted hover:text-ink">
            {{ $prev }}
        </button>
        <span class="rounded-full border border-line bg-card/80 px-4 py-1 text-sm font-semibold text-ink shadow-xs" wire:loading.class="opacity-50" wire:target="previousMonth,nextMonth">
            {{ $label }}
        </span>
        <button type="button" wire:click="nextMonth" class="tap truncate text-center text-sm font-medium text-muted hover:text-ink">
            {{ $next }}
        </button>
        <button type="button" wire:click="nextMonth" class="tap rounded-full p-2 text-muted hover:bg-card" aria-label="Próximo mês">
            @svg('heroicon-o-chevron-right', 'size-5')
        </button>
    </div>
@else
    <div class="flex items-center justify-between px-2 pb-2">
        <button type="button" wire:click="previousMonth" class="tap rounded-full p-2 text-muted hover:bg-card" aria-label="Mês anterior">
            @svg('heroicon-o-chevron-left', 'size-5')
        </button>
        <span class="text-base font-semibold" wire:loading.class="opacity-50" wire:target="previousMonth,nextMonth">{{ $label }}</span>
        <button type="button" wire:click="nextMonth" class="tap rounded-full p-2 text-muted hover:bg-card" aria-label="Próximo mês">
            @svg('heroicon-o-chevron-right', 'size-5')
        </button>
    </div>
@endif
