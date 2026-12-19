@props(['title', 'description' => null, 'periodKey' => null, 'periodLabel' => 'Reporting period'])

<header class="app-page-header @container/page-header">
    <div @class(['flex min-h-11 items-center justify-between gap-x-4', 'col-span-full' => !isset($filters)])>
        <h1 class="app-page-title">{{ $title }}</h1>
        @if ($slot->isNotEmpty())
            <div class="shrink-0">{{ $slot }}</div>
        @endif
    </div>
    @if ($periodKey)
        <div role="group" aria-label="{{ $periodLabel }}" class="col-span-full">
            <livewire:period-selector :key="$periodKey . '-period-selector'" />
        </div>
    @endif
    @isset($filters)
        <div class="col-span-full @min-[36rem]/page-header:col-start-2 @min-[36rem]/page-header:row-start-1">
            {{ $filters }}
        </div>
    @endisset
    @if ($description)
        <div class="col-span-full flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
            <p @class(['text-sm app-muted', 'max-w-2xl' => isset($secondary)])>{{ $description }}</p>
            {{ $secondary ?? '' }}
        </div>
    @endif
</header>
