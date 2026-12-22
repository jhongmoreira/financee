@props(['name', 'title' => null, 'bare' => false, 'zIndex' => 'z-50'])
{{--
    Abrir:  $dispatch('open-sheet', 'nome')  (sempre abre rolado para o topo)   |  Livewire: $this->dispatch('open-sheet', 'nome')
    Fechar: $dispatch('close-sheet', 'nome')  |  close() dentro do conteúdo
    No desktop vira um modal centralizado. Arraste para baixo para fechar no celular.
    Pilha global window.__openSheets garante que sub-sheets não destravem o scroll nem fechem o pai no Esc.
--}}
<div x-data="{
        sheetName: @js($name),
        open: false,
        dragY: 0,
        startY: null,
        syncStack(isOpen) {
            window.__openSheets = (window.__openSheets || []).filter((n) => n !== this.sheetName);
            if (isOpen) window.__openSheets.push(this.sheetName);
            document.body.style.overflow = window.__openSheets.length ? 'hidden' : '';
        },
        close() {
            this.open = false;
            this.dragY = 0;
            this.syncStack(false);
        },
        onEscape(e) {
            if (! this.open) return;
            const stack = window.__openSheets || [];
            if (stack.length === 0 || stack[stack.length - 1] === this.sheetName) {
                e.stopImmediatePropagation();
                this.close();
            }
        },
        destroy() {
            this.syncStack(false);
        },
        start(e) { this.startY = e.touches[0].clientY },
        move(e) { if (this.startY !== null) this.dragY = Math.max(0, e.touches[0].clientY - this.startY) },
        end() { if (this.dragY > 100) this.close(); this.dragY = 0; this.startY = null },
     }"
     x-on:open-sheet.window="if ($event.detail === sheetName || $event.detail?.[0] === sheetName) { open = true; syncStack(true); $nextTick(() => $refs.panel.scrollTop = 0) }"
     x-on:close-sheet.window="if ($event.detail === sheetName || $event.detail?.[0] === sheetName) close()"
     x-on:keydown.escape.window="onEscape($event)"
     class="relative {{ $zIndex }}" x-cloak>
    <div x-show="open" x-transition.opacity.duration.200ms @click="close()" class="fixed inset-0 bg-black/50"></div>

    <div x-show="open"
         x-transition:enter="transition duration-250 ease-out" x-transition:enter-start="translate-y-full lg:translate-y-4 lg:opacity-0" x-transition:enter-end="translate-y-0 lg:opacity-100"
         x-transition:leave="transition duration-200 ease-in" x-transition:leave-start="translate-y-0 lg:opacity-100" x-transition:leave-end="translate-y-full lg:translate-y-4 lg:opacity-0"
         :style="dragY ? `transform: translateY(${dragY}px)` : ''"
         x-ref="panel" role="dialog" aria-modal="true" data-sheet="{{ $name }}" @if ($title) aria-label="{{ $title }}" @endif
         class="fixed inset-x-0 bottom-0 max-h-[90dvh] overflow-y-auto overscroll-contain [overflow-anchor:none] rounded-t-3xl bg-card pb-safe shadow-2xl lg:inset-x-auto lg:bottom-auto lg:left-1/2 lg:top-1/2 lg:w-full lg:max-w-md lg:-translate-x-1/2 lg:-translate-y-1/2 lg:rounded-3xl">
        @if ($bare)
            {{ $slot }}
        @else
            <div class="sticky top-0 z-10 bg-card px-5 pt-3" @touchstart="start" @touchmove="move" @touchend="end">
                <div class="mx-auto mb-3 h-1.5 w-10 rounded-full bg-line lg:hidden"></div>
                @if ($title)
                    <div class="flex items-center justify-between pb-3">
                        <h2 class="text-lg font-semibold">{{ $title }}</h2>
                        <button type="button" @click="close()" class="tap -mr-2 rounded-full p-2 text-muted hover:bg-card-hover" aria-label="Fechar">
                            @svg('heroicon-o-x-mark', 'size-5')
                        </button>
                    </div>
                @endif
            </div>
            <div class="px-5 pb-6">
                {{ $slot }}
            </div>
        @endif
    </div>
</div>
