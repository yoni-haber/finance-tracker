<div class="space-y-4">
    <x-page-header title="Transactions">
        <x-slot:period class="@min-[42rem]:order-none @min-[42rem]:w-auto">
            <livewire:period-selector :key="'transactions-period-selector'" />
        </x-slot:period>
        <button type="button" wire:click="openModal" class="app-button-primary max-sm:px-3 max-[22rem]:text-xs" data-new-transaction aria-keyshortcuts="N" title="New transaction (N)">+ New transaction</button>
    </x-page-header>
    @php
        $hasSavedEntry = $savedDate && $savedTransactionId && $status === 'Transaction saved successfully.';
    @endphp
    @if ($status !== '' || session()->has('status'))
        <div class="rounded-md bg-emerald-50 border border-emerald-200 px-4 py-3 dark:bg-emerald-900/20 dark:border-emerald-800" data-action-feedback role="status">
            <p class="text-sm font-medium text-emerald-800 dark:text-emerald-300">{{ $status !== '' ? $status : session('status') }}</p>
            @if ($hasSavedEntry)
                <button type="button" class="app-link min-h-10 text-sm" wire:click="viewSavedEntry">View saved entry · {{ \Carbon\Carbon::parse($savedDate)->format('j M Y') }}</button>
            @endif
        </div>
    @endif

    {{-- Main ledger card --}}
    <div class="app-card @container/ledger min-w-0 overflow-hidden">

        {{-- Toolbar --}}
        @php
            $activeFilters = count(array_filter([$filterParentCategory, $filterSubCategory, $filterType, $filterImportId]));
        @endphp
        <div class="flex flex-col gap-2 border-b border-app-border px-4 pt-4 pb-2 sm:gap-3 sm:p-5" x-data="{ filtersOpen: false }">
            <div class="flex flex-col gap-3 text-sm sm:flex-row sm:items-end">
                <div class="min-w-0 flex-1">
                    <label for="transaction-search" class="mb-1.5 block text-xs font-semibold uppercase tracking-wide app-muted">Search transactions</label>
                    <div class="relative">
                        <svg aria-hidden="true" class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-zinc-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7" stroke-width="1.8"/><path d="m16 16 4 4" stroke-linecap="round" stroke-width="1.8"/></svg>
                        <input id="transaction-search" type="search" wire:model.live.debounce.300ms="search"
                               placeholder="Description or amount"
                               class="app-field w-full border-2 border-zinc-300 bg-white py-2 pl-10 pr-3 text-sm shadow-sm hover:border-zinc-400 focus:border-emerald-600 dark:border-zinc-600 dark:bg-zinc-900 dark:hover:border-zinc-500" />
                    </div>
                </div>
                <div class="flex items-center gap-3 max-[23rem]:block sm:block">
                    <label for="transaction-search-scope" class="shrink-0 text-xs font-semibold uppercase tracking-wide app-muted max-[23rem]:mb-1.5 max-[23rem]:block sm:mb-1.5 sm:block">Search in</label>
                    <select id="transaction-search-scope" wire:model.live="searchScope" class="app-field app-filter-select min-w-0 flex-1 max-[23rem]:w-full sm:w-52">
                        <option value="month">{{ $periodLabel }}</option>
                        <option value="history">History to today</option>
                    </select>
                </div>
                <span wire:loading wire:target="search,searchScope" role="status" class="sr-only">Searching…</span>
            </div>
            <div class="flex items-center justify-between gap-2 text-sm sm:hidden">
                <button type="button" class="app-link inline-flex min-h-11 items-center gap-2" data-toggle-filters
                        x-on:click="filtersOpen = !filtersOpen" x-bind:aria-expanded="filtersOpen" aria-controls="ledger-filters">
                    Filters{{ $activeFilters ? ' (' . $activeFilters . ')' : '' }}
                    <flux:icon.chevron-down class="size-4" x-bind:class="{ 'rotate-180': filtersOpen }" />
                </button>
                @if ($activeFilters || $search || $scope === 'all')
                    <button type="button" class="app-link min-h-11" wire:click="clearFilters" x-on:click="filtersOpen = false">Clear filters</button>
                @endif
            </div>
            <div id="ledger-filters" x-bind:class="{ 'max-sm:hidden': !filtersOpen }" class="flex flex-wrap items-center gap-2 text-sm">
                <span class="mr-1 text-xs font-semibold uppercase tracking-wider app-muted sm:sr-only @min-[48rem]/ledger:not-sr-only">Filter by</span>
                <select wire:model.live="filterParentCategory"
                        aria-label="Category filter" class="app-field app-filter-select min-w-0 flex-1 max-sm:basis-2/3 sm:w-40 sm:flex-none @min-[48rem]/ledger:w-48 {{ $filterParentCategory ? 'app-filter-select-active' : '' }}">
                    <option value="">All categories</option>
                    <option value="{{ \App\Models\Transaction::FILTER_UNCATEGORISED }}">Uncategorised</option>
                    @foreach ($filterCategories as $parent)
                        <option value="{{ $parent->id }}">{{ $parent->name }}</option>
                    @endforeach
                </select>
                @if ($filterSubCategories->isNotEmpty())
                    <select wire:model.live="filterSubCategory"
                            aria-label="Subcategory filter" class="app-field app-filter-select min-w-0 flex-1 max-sm:basis-full sm:w-48 sm:flex-none {{ $filterSubCategory ? 'app-filter-select-active' : '' }}">
                        <option value="">All subcategories</option>
                        @foreach ($filterSubCategories as $sub)
                            <option value="{{ $sub->id }}">{{ $sub->name }}</option>
                        @endforeach
                    </select>
                @endif
                <select wire:model.live="filterType"
                        aria-label="Transaction type filter" class="app-field app-filter-select min-w-32 flex-1 sm:w-36 sm:flex-none {{ $filterType ? 'app-filter-select-active' : '' }}">
                    <option value="">All types</option>
                    <option value="{{ \App\Models\Transaction::TYPE_INCOME }}">Money in</option>
                    <option value="{{ \App\Models\Transaction::TYPE_EXPENSE }}">Money out</option>
                </select>
                @if ($search || $scope === 'all' || $filterParentCategory || $filterSubCategory || $filterType || $filterImportId)
                    <button type="button" wire:click="clearFilters" class="app-link min-h-11 shrink-0 text-sm max-sm:hidden">Clear filters</button>
                @endif
            </div>
            @if ($activeFilters)
                <p class="break-words text-sm app-muted sm:hidden" x-show="!filtersOpen">{{ collect([
                    $filterParentCategory === \App\Models\Transaction::FILTER_UNCATEGORISED ? 'Uncategorised' : $filterCategories->firstWhere('id', $filterParentCategory)?->name,
                    $filterSubCategories->firstWhere('id', $filterSubCategory)?->name,
                    $filterType ? ($filterType === 'expense' ? 'Money out' : 'Money in') : null,
                ])->filter()->join(' · ') }}</p>
            @endif
            @if ($filterImportId)<p class="text-xs app-muted">Showing transactions from imported statement #{{ $filterImportId }}. You can edit an entry here to correct it.</p>@endif
        </div>

        @php
            $count = $showingAllDates ? $transactions->total() : $transactions->count();
            $searchRange = $monthSearch ? $periodLabel . ', including scheduled entries' : 'All history through today · ' . today()->format('j M Y');
        @endphp
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-app-border px-4 py-2 text-xs app-muted sm:px-5">
            <p role="status">
                @if ($searching)
                    {{ $count }} {{ \Illuminate\Support\Str::plural('result', $count) }} · {{ $searchRange }}
                @elseif ($showingRecorded)
                    {{ $count }} {{ \Illuminate\Support\Str::plural('transaction', $count) }} · All recorded dates · Projected occurrences excluded
                @else
                    {{ $count }} {{ \Illuminate\Support\Str::plural('transaction', $count) }} in the selected month
                @endif
            </p>
            @if ($showingRecorded || ($searching && !$monthSearch))
                <button type="button" wire:click="showSelectedMonth" class="app-link min-h-10 text-sm">View selected month</button>
            @elseif (!$searching)
                <button type="button" wire:click="$set('scope', 'all')" class="app-link min-h-9 text-sm">View all recorded dates</button>
            @endif
        </div>

        @if ($subtotals)
            <div class="flex flex-wrap gap-x-6 gap-y-3 border-b border-app-border px-4 py-3 text-sm tabular-nums sm:px-5">
                @foreach (['income' => 'Income', 'spending' => 'Spending', 'invested' => 'Invested', 'transfers' => 'Savings transfers'] as $metric => $label)
                    @continue(!$subtotals['projected'][$metric])
                    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1 max-sm:w-full" data-finance="{{ $metric === 'transfers' ? 'savings' : $metric }}">
                        <strong class="finance-ink max-sm:w-full">{{ $label }}</strong>
                        @unless ($period->startOfMonth()->isFuture())
                            <span class="inline-flex gap-x-1.5 max-sm:w-full max-sm:justify-between">{{ $period->isCurrentMonth() ? 'Actual to date' : 'Month total' }} <b>{{ \App\Support\Money::displayPennies($subtotals['actual'][$metric]) }}</b></span>
                        @endunless
                        @unless ($period->startOfMonth()->endOfMonth()->isPast())
                            <span class="inline-flex gap-x-1.5 max-sm:w-full max-sm:justify-between">Projected <b>{{ \App\Support\Money::displayPennies($subtotals['projected'][$metric]) }}</b></span>
                        @endunless
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Ledger table --}}
        <div class="hidden overflow-x-auto @min-[55rem]/ledger:block">
            <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
                <thead class="bg-zinc-50 dark:bg-zinc-800">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Date</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Category</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Direction</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Amount</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Description</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($transactions as $transaction)
                        <tr @if ($hasSavedEntry && $transaction->id === $savedTransactionId && $transaction->date->toDateString() === $savedDate) data-saved-row tabindex="-1" @endif class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50" data-finance="{{ \App\Support\MonthlyFlow::metric($transaction) ?? 'savings' }}">
                            <td class="max-w-44 px-3 py-2 text-zinc-700 dark:text-zinc-300">
                                {{ \Carbon\Carbon::parse($transaction->date)->format('j M Y') }}
                                @if ($showingRecorded && $transaction->is_recurring)
                                    <span class="block text-xs text-zinc-500 dark:text-zinc-400">Recurring series · Started {{ \Carbon\Carbon::parse($transaction->date)->format('j M Y') }}</span>
                                @elseif ($transaction->getAttribute('projected'))
                                    <span class="block text-xs app-muted">{{ $transaction->date->isAfter(today()) ? 'Scheduled occurrence' : 'Recurring occurrence' }}</span>
                                @else
                                    <span class="block text-xs app-muted">{{ $transaction->date->isAfter(today()) ? 'Upcoming' : 'Recorded' }}</span>
                                @endif
                            </td>
                            <td class="max-w-40 [overflow-wrap:anywhere] px-3 py-2 text-zinc-700 dark:text-zinc-300">{{ $transaction->category?->name ?? 'Uncategorised' }}</td>
                            <td class="whitespace-nowrap px-3 py-2">
                                <span class="finance-tag">
                                    {{ $transaction->type === \App\Models\Transaction::TYPE_INCOME ? 'Money in' : 'Money out' }}
                                </span>
                                @if ($transaction->is_recurring)
                                    <span class="ml-1 text-xs text-zinc-600 dark:text-zinc-400" title="Recurring {{ ucfirst($transaction->frequency) }}">↻</span>
                                @endif
                            </td>
                            <td class="finance-ink px-3 py-2 text-right font-semibold tabular-nums">
                                {{ \App\Support\Money::format($transaction->amount) }}
                            </td>
                            <td class="max-w-xs [overflow-wrap:anywhere] px-3 py-2 text-app-ink">{{ $transaction->description }}</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                <button type="button" @if ($transaction->is_recurring && !$showingRecorded) wire:click="edit({{ $transaction->id }}, '{{ $transaction->date->toDateString() }}')" @else wire:click="edit({{ $transaction->id }})" @endif
                                        wire:loading.attr="disabled" wire:target="edit"
                                        class="app-row-action">{{ $transaction->is_recurring ? ($showingRecorded ? 'Edit series' : 'Edit occurrence') : 'Edit' }}<span class="sr-only"> {{ $transaction->description }} on {{ $transaction->date->format('j M Y') }}</span></button>
                                <button
                                    type="button"
                                    @if ($showingRecorded && $transaction->is_recurring)
                                        wire:click="confirmDelete({{ $transaction->id }})"
                                    @else
                                        wire:click="confirmDelete({{ $transaction->id }}, '{{ \Carbon\Carbon::parse($transaction->date)->toDateString() }}')"
                                    @endif
                                    wire:loading.attr="disabled"
                                    wire:target="confirmDelete"
                                    class="app-row-action app-row-action-danger"
                                >{{ $showingRecorded && $transaction->is_recurring ? 'Delete series' : ($transaction->is_recurring ? 'Delete occurrence' : 'Delete') }}<span class="sr-only"> {{ $transaction->description }} on {{ $transaction->date->format('j M Y') }}</span></button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-8 text-center text-sm text-zinc-600 dark:text-zinc-400">
                                @if ($searching)
                                    {{ $filterParentCategory || $filterSubCategory || $filterType ? 'No transactions match this search and the active filters.' : 'No transactions match this search.' }}
                                @elseif ($showingRecorded)
                                    No recorded transactions match these filters across all dates.
                                @else
                                    {{ $filterParentCategory || $filterSubCategory || $filterType ? 'No transactions found for this period with the active filters.' : 'No transactions found for this period.' }}
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="divide-y divide-app-border @min-[55rem]/ledger:hidden">
            @forelse ($transactions as $transaction)
                <article @if ($hasSavedEntry && $transaction->id === $savedTransactionId && $transaction->date->toDateString() === $savedDate) data-saved-row tabindex="-1" @endif class="p-4 @min-[38rem]/ledger:flex @min-[38rem]/ledger:items-center @min-[38rem]/ledger:gap-6">
                    <div class="flex min-w-0 flex-1 items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="break-words text-sm font-semibold">{{ $transaction->description ?: ($transaction->category?->name ?? 'Transaction') }}</p>
                            <p class="mt-1 break-words text-xs app-muted">{{ \Carbon\Carbon::parse($transaction->date)->format('j M Y') }} · {{ $transaction->category?->name ?? 'Uncategorised' }}</p>
                            @if ($transaction->getAttribute('projected'))
                                <span class="app-badge mt-2 bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                                    {{ $transaction->date->isAfter(today()) ? 'Scheduled' : 'Recurring' }}<span class="max-[23rem]:sr-only"> occurrence</span> · {{ ucfirst($transaction->frequency) }}
                                </span>
                            @elseif ($transaction->is_recurring)
                                <span class="app-badge mt-2 max-[23rem]:rounded-lg bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">Recorded · Recurring {{ $transaction->frequency }}</span>
                            @else
                                <span class="app-badge mt-2 max-[23rem]:rounded-lg bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">{{ $transaction->date->isAfter(today()) ? 'Upcoming' : 'Recorded' }}</span>
                            @endif
                        </div>
                        <span class="finance-ink shrink-0 text-sm font-semibold tabular-nums" data-finance="{{ \App\Support\MonthlyFlow::metric($transaction) ?? 'savings' }}">{{ $transaction->type === \App\Models\Transaction::TYPE_INCOME ? '+' : '−' }}{{ \App\Support\Money::format($transaction->amount) }}</span>
                    </div>
                    <div class="mt-2 flex gap-5 border-t border-app-border pt-1 text-sm @min-[38rem]/ledger:mt-0 @min-[38rem]/ledger:w-64 @min-[38rem]/ledger:shrink-0 @min-[38rem]/ledger:justify-end @min-[38rem]/ledger:border-0 @min-[38rem]/ledger:pt-0">
                        <button type="button" @if ($transaction->is_recurring && !$showingRecorded) wire:click="edit({{ $transaction->id }}, '{{ $transaction->date->toDateString() }}')" @else wire:click="edit({{ $transaction->id }})" @endif class="app-link inline-flex min-h-11 min-w-11 items-center @min-[38rem]/ledger:w-28 @min-[38rem]/ledger:justify-end">{{ $showingRecorded && $transaction->is_recurring ? 'Edit series' : 'Edit' }}@if (!$showingRecorded && $transaction->is_recurring)<span class="max-[23rem]:sr-only">&nbsp;occurrence</span>@endif<span class="sr-only"> {{ $transaction->description }} on {{ $transaction->date->format('j M Y') }}</span></button>
                        <button type="button"
                            @if ($showingRecorded && $transaction->is_recurring)
                                wire:click="confirmDelete({{ $transaction->id }})"
                            @else
                                wire:click="confirmDelete({{ $transaction->id }}, '{{ \Carbon\Carbon::parse($transaction->date)->toDateString() }}')"
                            @endif
                            class="inline-flex min-h-11 items-center font-medium text-rose-700 dark:text-rose-400 @min-[38rem]/ledger:w-32 @min-[38rem]/ledger:justify-end">{{ $showingRecorded && $transaction->is_recurring ? 'Delete series' : 'Delete' }}@if (!$showingRecorded && $transaction->is_recurring)<span class="max-[23rem]:sr-only">&nbsp;occurrence</span>@endif<span class="sr-only"> {{ $transaction->description }} on {{ $transaction->date->format('j M Y') }}</span></button>
                    </div>
                </article>
            @empty
                <p class="app-empty m-4">{{ $searching ? 'No transactions match your search.' : ($showingRecorded ? 'No recorded transactions match these filters across all dates.' : ($filterParentCategory || $filterSubCategory || $filterType ? 'No transactions match these filters for this month.' : 'No transactions for this month yet. Add one to start your ledger.')) }}</p>
            @endforelse
        </div>
        @if ($showingAllDates && $transactions->hasPages())
            <div class="border-t border-zinc-200 px-4 py-3 dark:border-zinc-700">{{ $transactions->links() }}</div>
        @endif
    </div>

    {{-- Transaction form modal --}}
    <flux:modal
        name="transaction-form"
        @close="resetForm"
        x-data="transactionForm"
        x-on:open-transaction-modal.window="$flux.modal('transaction-form').show(); $nextTick(() => { $el.querySelector(focusTarget()).focus({ preventScroll: true }); $el.querySelector('dialog').scrollTop = 0; suggest() })"
        x-on:close-transaction-modal.window="$flux.modal('transaction-form').close()"
        focusable
        class="min-w-0 w-[calc(100vw-2rem)] max-w-2xl"
    >
        <div class="space-y-5">
            <div>
                <flux:heading size="lg" level="2" tabindex="-1" autofocus data-transaction-heading class="focus:outline-none">{{ $transactionId ? ($seriesStart ? ($editScope === 'only' ? 'Edit occurrence' : 'Edit recurring series') : 'Edit transaction') : 'New transaction' }}</flux:heading>
                <p class="mt-1 text-sm app-muted">{{ $occurrenceDate ? 'Selected payment · ' . \Carbon\Carbon::parse($occurrenceDate)->format('j M Y') : ($transactionId ? 'Review the details below before saving your changes.' : 'Check the date if this entry belongs in another month.') }}</p>
            </div>
            @if ($occurrenceDate)
                <div>
                    <label class="app-form-label" for="transaction-edit-scope">Apply changes to</label>
                    <select id="transaction-edit-scope" class="app-field mt-1.5 w-full max-[23rem]:text-sm" wire:model.live="editScope">
                        <option value="only">This occurrence only</option>
                        <option value="future">This and future dates</option>
                        <option value="series">Entire series</option>
                    </select>
                    @if ($editScope === 'only')
                        <p class="mt-2 text-sm app-muted">This payment becomes a separate entry. Other dates stay unchanged.</p>
                    @elseif ($editScope === 'future')
                        <p class="mt-2 text-sm app-muted">Earlier payments stay unchanged. The new schedule starts on the date below.</p>
                    @endif
                </div>
            @endif
            @if ($seriesStart && $editScope === 'series')
                <p class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900/50 dark:bg-amber-900/20 dark:text-amber-200">Changes to this series affect its generated occurrences. Use “This and future dates” on a dated entry to preserve earlier amounts.</p>
            @endif
            <form wire:submit.prevent="save" class="space-y-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label for="transaction-amount" class="app-form-label">Amount (£)</label><input id="transaction-amount" type="number" min="0" step="0.01" inputmode="decimal" wire:model="amount" placeholder="0.00" @error('amount') aria-invalid="true" aria-describedby="transaction-amount-error" @enderror class="app-field mt-1.5 w-full" />@error('amount') <p id="transaction-amount-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror</div>
                    <div><label for="transaction-direction" class="app-form-label">Direction</label><select id="transaction-direction" wire:model.live="type" x-on:change="shortcuts = []; $nextTick(() => suggest())" @error('type') aria-invalid="true" aria-describedby="transaction-direction-error" @enderror class="app-field mt-1.5 w-full"><option value="{{ \App\Models\Transaction::TYPE_INCOME }}">Money in</option><option value="{{ \App\Models\Transaction::TYPE_EXPENSE }}">Money out</option></select>@error('type') <p id="transaction-direction-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror</div>
                    <div><label for="transaction-date" class="app-form-label">{{ $is_recurring ? 'First scheduled date' : 'Date' }}</label><div class="app-field app-date-field mt-1.5 w-full"><input id="transaction-date" type="date" wire:model.live="date" @error('date') aria-invalid="true" aria-describedby="transaction-date-error" @enderror /></div>@error('date') <p id="transaction-date-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror</div>
                    <div><label for="transaction-category" class="app-form-label">Category</label><select id="transaction-category" wire:model="category_id" @error('category_id') aria-invalid="true" aria-describedby="transaction-category-error" @enderror class="app-field mt-1.5 w-full"><option value="">Uncategorised</option><x-transaction-category-options :categories="$formCategories" /></select>@error('category_id') <p id="transaction-category-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror</div>
                </div>
                <div><label for="transaction-description" class="app-form-label">Description <span class="normal-case font-normal app-muted">(optional)</span></label><textarea id="transaction-description" wire:model="description" x-on:input.debounce.350ms="suggest()" rows="2" placeholder="What was this for?" @error('description') aria-invalid="true" aria-describedby="transaction-description-error" @enderror class="app-field mt-1.5 w-full"></textarea>@error('description') <p id="transaction-description-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror</div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" x-show="shortcuts.length" x-cloak wire:ignore>
                    <span class="text-xs app-muted" x-text="shortcuts.some(item => item.suggested) ? 'Suggested' : 'Frequent categories'"></span>
                    <template x-for="item in shortcuts" :key="item.id">
                        <button type="button" class="app-link inline-flex min-h-10 max-w-full items-center gap-1"
                                x-on:click="$wire.category_id = item.id" x-bind:aria-pressed="Number($wire.category_id) === item.id">
                            <span x-text="item.name" class="truncate"></span>
                            <flux:icon.check x-show="Number($wire.category_id) === item.id" class="size-4" aria-hidden="true" />
                        </button>
                    </template>
                </div>
                @unless ($occurrenceDate && $editScope === 'only')
                <div class="rounded-xl border border-app-border bg-zinc-50/50 p-4 dark:bg-zinc-800/40">
                    @if ($seriesStart)
                        <p class="text-sm font-semibold">Repeat schedule</p>
                        <p class="mt-1 text-xs app-muted">Set an end date to stop future payments while keeping earlier ones.</p>
                    @else
                    <label class="flex cursor-pointer items-center gap-2.5"><input type="checkbox" wire:model.live="is_recurring" class="rounded border-zinc-300 text-emerald-600 focus:ring-emerald-500" /><span class="text-sm font-semibold">Repeat this transaction</span></label>
                    <p class="mt-1 pl-7 text-xs app-muted">Use this for regular income or payments. The schedule contributes to projected totals.</p>
                    @endif
                    @if ($is_recurring)
                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            <div><label for="transaction-frequency" class="app-form-label">Frequency</label><select id="transaction-frequency" wire:model.live="frequency" @error('frequency') aria-invalid="true" aria-describedby="transaction-frequency-error" @enderror class="app-field mt-1.5 w-full"><option value="">Select frequency</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="yearly">Yearly</option></select>@error('frequency') <p id="transaction-frequency-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror</div>
                            <div>
                                <label class="flex min-h-11 cursor-pointer items-center gap-2.5"><input type="checkbox" wire:model.live="hasEndDate" class="rounded border-zinc-300 text-emerald-600 focus:ring-emerald-500" /><span class="text-sm font-medium">Set an end date</span></label>
                                @if ($hasEndDate)
                                    <label for="transaction-recurrence-end" class="app-form-label">Repeat until</label>
                                    <div class="app-field app-date-field mt-1.5 w-full"><input id="transaction-recurrence-end" type="date" wire:model.live="recurring_until" required aria-describedby="transaction-recurrence-end-help{{ $errors->has('recurring_until') ? ' transaction-recurrence-end-error' : '' }}" @error('recurring_until') aria-invalid="true" @enderror /></div>
                                    <p id="transaction-recurrence-end-help" class="mt-1.5 text-xs app-muted">Choose the last date payments can occur, including that date.</p>
                                    @error('recurring_until') <p id="transaction-recurrence-end-error" class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror
                                @else
                                    <p class="text-sm app-muted">No end date · Repeats indefinitely.</p>
                                @endif
                            </div>
                        </div>
                        @php $preview = $this->recurringPreview(); @endphp
                        @if ($preview)
                            <div class="mt-4 rounded-lg bg-app-surface p-3 text-sm"><p class="font-semibold">Expected dates</p><p class="mt-1 app-muted">{{ implode(' · ', $preview) }}</p><p class="mt-1 text-xs app-muted">Preview of the first three scheduled dates, subject to skipped occurrences.</p></div>
                        @elseif ($frequency && $date)
                            <p class="mt-3 text-xs app-muted">Choose a valid start date and end date to preview this schedule.</p>
                        @endif
                    @endif
                </div>
                @endunless
                @error('save') <p class="app-form-error" role="alert" data-action-error>{{ $message }}</p> @enderror
                <div class="app-form-actions"><flux:modal.close><button type="button" class="app-button-secondary">Cancel</button></flux:modal.close><button type="submit" wire:loading.attr="disabled" wire:target="save" class="app-button-primary"><span wire:loading.remove wire:target="save">{{ $seriesStart ? match ($editScope) { 'only' => 'Save occurrence', 'future' => 'Save from this date', default => 'Save entire series' } : ($transactionId ? 'Save changes' : 'Add transaction') }}</span><span wire:loading wire:target="save">Saving…</span></button></div>
            </form>
        </div>
    </flux:modal>

    <flux:modal
        name="delete-transaction"
        x-on:open-delete-transaction-modal.window="$flux.modal('delete-transaction').show()"
        x-on:close-delete-transaction-modal.window="$flux.modal('delete-transaction').close()"
        focusable
        class="max-w-lg"
    >
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Delete transaction?</flux:heading>
                <flux:subheading class="mt-2">
                    @if ($deletingIsRecurring)
                        @if ($deletingOccurrenceDate)
                            Remove only the occurrence on {{ \Carbon\Carbon::hasFormat($deletingOccurrenceDate, 'Y-m-d') ? \Carbon\Carbon::parse($deletingOccurrenceDate)->format('j M Y') : $deletingOccurrenceDate }} for <strong>{{ $deletingDescription }}</strong>. Other dates will stay unchanged.
                        @else
                            This permanently deletes the entire recurring series for <strong>{{ $deletingDescription }}</strong>.
                        @endif
                    @else
                        This permanently deletes <strong>{{ $deletingDescription }}</strong>.
                    @endif
                </flux:subheading>
            </div>

            @error('delete') <p class="text-sm text-rose-600" data-action-error role="alert">{{ $message }}</p> @enderror

            <div class="flex flex-wrap justify-end gap-3">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                @if ($deletingIsRecurring)
                    @if ($deletingOccurrenceDate)
                        <flux:button variant="danger" wire:click="delete(false)" wire:loading.attr="disabled" wire:target="delete">
                            Delete this occurrence
                        </flux:button>
                    @else
                    <flux:button variant="danger" wire:click="delete(true)" wire:loading.attr="disabled" wire:target="delete">
                        Delete entire series
                    </flux:button>
                    @endif
                @else
                    <flux:button variant="danger" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                        Delete transaction
                    </flux:button>
                @endif
            </div>
        </div>
    </flux:modal>
</div>
