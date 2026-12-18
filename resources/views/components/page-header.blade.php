@props(['title', 'description' => null, 'periodKey' => null, 'periodLabel' => 'Reporting period'])

<header class="app-page-header @container/page-header">
    <div class="flex min-h-11 items-center justify-between gap-x-4">
        <h1 class="app-page-title">{{ $title }}</h1>
        @if ($slot->isNotEmpty())
            <div class="shrink-0">{{ $slot }}</div>
        @endif
    </div>
    @if ($periodKey)
        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
            <div role="group" aria-label="{{ $periodLabel }}" class="max-w-full">
                <livewire:period-selector :key="$periodKey . '-period-selector'" />
            </div>
            {{ $filters ?? '' }}
        </div>
    @endif
    @if ($description)
        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
            <p class="max-w-2xl text-sm app-muted">{{ $description }}</p>
            {{ $secondary ?? '' }}
        </div>
    @endif
</header>
