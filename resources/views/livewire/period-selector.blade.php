<div class="app-period-controls w-fit max-w-full">
    <div class="flex flex-wrap items-center gap-1 min-[25rem]:gap-2">
        <button
            type="button"
            wire:click="previousMonth"
            @disabled(! $canGoPrevious)
            aria-label="Previous month"
            class="app-button-secondary h-11 w-9 shrink-0 !p-0 disabled:hover:bg-app-surface sm:w-11"
        >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
        </button>

        <select
            wire:model.live="month"
            aria-label="Month"
            class="app-field app-filter-select app-period-select w-[4.5rem] shrink-0 sm:w-20 sm:!pr-8"
        >
            @foreach (range(1, 12) as $m)
                <option value="{{ $m }}">{{ now()->startOfYear()->month($m)->shortMonthName }}</option>
            @endforeach
        </select>

        <select
            wire:model.live="year"
            aria-label="Year"
            class="app-field app-filter-select app-period-select w-20 shrink-0 sm:w-24 sm:!pr-8"
        >
            @foreach ($years as $y)
                <option value="{{ $y }}">{{ $y }}</option>
            @endforeach
        </select>

        <button
            type="button"
            wire:click="nextMonth"
            @disabled(! $canGoNext)
            aria-label="Next month"
            class="app-button-secondary h-11 w-9 shrink-0 !p-0 disabled:hover:bg-app-surface sm:w-11"
        >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
        </button>
        @unless ($isCurrent)
            <button type="button" wire:click="today" class="app-link inline-flex min-h-11 min-w-8 items-center justify-center text-sm" title="Today">
                <flux:icon.calendar-days class="size-5 min-[22rem]:hidden" />
                <span class="max-[22rem]:sr-only">Today</span>
            </button>
        @endunless
    </div>
</div>
