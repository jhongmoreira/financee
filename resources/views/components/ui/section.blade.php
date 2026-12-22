@props(['title' => null])
<section {{ $attributes->class('px-4') }}>
    @if ($title)
        <div class="mb-2 flex items-center justify-between gap-2 px-1">
            <h2 class="text-xs font-semibold uppercase tracking-wider text-muted">{{ $title }}</h2>
            @isset($action)
                {{ $action }}
            @endisset
        </div>
    @endif
    {{ $slot }}
</section>
