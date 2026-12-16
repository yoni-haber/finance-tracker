<div class="space-y-5">
    <header class="mb-6 space-y-4">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <h1 class="app-page-title">Budgets</h1>
                <p class="mt-2 text-sm app-muted">Keep an eye on spending limits and investment goals for {{ $periodLabel }}.</p>
            </div>
            <livewire:period-selector :key="'budgets-period-selector'" />
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="ml-auto flex flex-wrap justify-end gap-2" data-header-actions="right">
                <button type="button" wire:click="copyFromPreviousMonth" wire:loading.attr="disabled" wire:target="copyFromPreviousMonth" class="app-button-secondary" title="Copy budgets from {{ $previousPeriodLabel }} into {{ $periodLabel }}">
                    <span wire:loading.remove wire:target="copyFromPreviousMonth">Copy previous month</span>
                    <span wire:loading wire:target="copyFromPreviousMonth">Copying…</span>
                </button>
                <button type="button" wire:click="openModal" class="app-button-primary">+ New budget</button>
            </div>
        </div>
    </header>
    <div class="grid gap-3 lg:grid-cols-2">
        @foreach ([
            ['Budgeted spending', $budgetTotals['planned'], $budgetTotals['spent'], $budgetTotals['projected'], false],
            ['Investment goals', $investmentTotals['target'], $investmentTotals['invested'], $investmentTotals['projected'], true],
        ] as [$heading, $limit, $actual, $projected, $investment])
            <section class="app-card min-w-0 p-4 sm:p-5" aria-label="{{ $heading }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="text-lg font-semibold">{{ $heading }}</h2>
                    <span class="text-sm tabular-nums app-muted">£{{ \App\Support\Money::formatPennies($limit) }} {{ $investment ? 'target' : 'planned' }}</span>
                </div>
                <dl class="mt-3 grid grid-cols-[1fr_auto_auto] items-baseline gap-x-3 text-sm tabular-nums">
                    @foreach (['actual' => $actual, 'projected' => $projected] as $basis => $value)
                        @continue($basis === 'actual' ? !$showActual : !$showProjected)
                        @php
                            $balance = $limit - $value;
                            $tone = match (true) {
                                $investment && $balance > 0 => 'text-finance-investment',
                                !$investment && $balance < 0 => $basis === 'actual' ? 'text-rose-700 dark:text-finance-negative' : 'text-finance-warning',
                                default => 'text-finance-positive',
                            };
                        @endphp
                        <div class="col-span-full grid grid-cols-subgrid items-baseline border-t border-app-border pt-3 first:border-0 first:pt-0 last:mt-3 only:mt-0">
                            <dt class="app-muted">
                                @if ($basis === 'projected')
                                    Projected<span class="max-sm:sr-only"> month-end</span>
                                @else
                                    {{ $showProjected ? 'Actual to date' : 'Month total' }}
                                @endif
                            </dt>
                            <dd class="text-right text-base font-semibold sm:text-lg">{{ $value < 0 ? '−' : '' }}£{{ \App\Support\Money::formatPennies(abs($value)) }}</dd>
                            <dd class="text-right font-medium {{ $tone }}">
                                @if ($investment && $balance <= 0)
                                    {{ $limit === 0 ? 'No target' : 'Goal met' }}
                                @else
                                    £{{ \App\Support\Money::formatPennies(abs($balance)) }} {{ $investment ? 'to goal' : ($balance < 0 ? 'over' : 'left') }}
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        @endforeach
    </div>
    {{-- Status messages --}}
    @if (session()->has('status'))
        <div class="rounded-md bg-emerald-50 border border-emerald-200 px-4 py-3 dark:bg-emerald-900/20 dark:border-emerald-800" data-action-feedback role="status">
            <p class="text-sm font-medium text-emerald-800 dark:text-emerald-300">{{ session('status') }}</p>
        </div>
    @endif
    @if (session()->has('copy_status'))
        <div class="rounded-md bg-blue-50 border border-blue-200 px-4 py-3 dark:bg-blue-900/20 dark:border-blue-800" data-action-feedback role="status">
            <p class="text-sm font-medium text-blue-800 dark:text-blue-300">{{ session('copy_status') }}</p>
        </div>
    @endif

    {{-- Main budgets card --}}
    <div class="app-card overflow-hidden">

        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-app-border p-4 sm:p-5">
            <div class="min-w-0 flex-1 basis-80">
                <h2 class="font-semibold">Budget progress</h2>
                <p class="mt-1 text-sm app-muted">
                    @if ($showActual && $showProjected)
                        Bars show usage through today, including recurring entries. Projections include later scheduled transactions.
                    @elseif ($showProjected)
                        Projections include all scheduled transactions for {{ $periodLabel }}.
                    @else
                        Final totals include all recurring entries for {{ $periodLabel }}.
                    @endif
                </p>
            </div>
            <select wire:model.live="filterCategory" aria-label="Filter budgets by category" class="app-field app-filter-select text-sm">
                <option value="">All categories</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}">{{ $category->name }}{{ $category->expense_treatment === \App\Models\Category::TREATMENT_INVESTMENT ? ' · Investment goal' : '' }}</option>
                @endforeach
            </select>
        </div>

        {{-- Budgets table --}}
        <div class="hidden overflow-x-auto md:block" role="region" aria-label="Budget progress for {{ $periodLabel }}" tabindex="0">
            <table class="w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
                <thead class="bg-zinc-50 dark:bg-zinc-800">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Category</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Limit / target</th>
                        @if ($showActual)
                            <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide app-muted">{{ $showProjected ? 'Actual to date' : 'Month total' }}</th>
                            <th class="min-w-28 px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide app-muted">Progress</th>
                        @endif
                        @if ($showProjected)
                            <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide app-muted">Projected month-end</th>
                        @endif
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($budgetRows as $row)
                        @php
                            $budget = $row['budget'];
                            $summary = $row['summary'];
                            $budgetTone = match ($summary['status']) {
                                'near' => 'text-finance-warning',
                                'limit', 'over' => 'text-finance-negative',
                                'goal-short' => 'text-finance-investment',
                                default => 'text-finance-positive',
                            };
                            $budgetBar = match ($summary['status']) {
                                'near' => 'bg-finance-warning',
                                'limit', 'over' => 'bg-finance-negative',
                                'goal-short' => 'bg-finance-investment',
                                default => 'bg-finance-positive',
                            };
                            $budgetUsageLabel = match (true) {
                                $summary['percent'] === null => 'Over limit',
                                $summary['status'] === 'safe' && $summary['percent'] >= 80 => 'Just under 80%',
                                $summary['status'] === 'near' && $summary['percent'] >= 100 => 'Just under 100%',
                                default => $summary['percent'] . '%',
                            };
                        @endphp
                        <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-3 py-2 font-medium text-zinc-900 dark:text-white"><a class="app-link" href="{{ route('transactions', ['type' => 'expense', 'category' => $budget->category_id]) }}" wire:navigate>{{ $budget->category->name }}</a>@if ($summary['isInvestment']) <span class="app-badge ml-1">Investment goal</span>@endif</td>
                            <td class="px-3 py-2 text-right font-medium tabular-nums text-zinc-900 dark:text-white">{{ \App\Support\Money::format($summary['budget']) }}</td>
                            @if ($showActual)
                                <td class="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                    <span class="font-medium">{{ \App\Support\Money::format($summary['actual']) }}</span>
                                    <span class="block text-xs {{ $budgetTone }}">
                                        @if ($summary['isInvestment'])
                                            {{ $summary['goalMet'] ? 'Goal met' : \App\Support\Money::format($summary['remaining']) . ' to goal' }}
                                        @else
                                            {{ \App\Support\Money::format($summary['overspent'] ? $summary['over'] : $summary['remaining']) }} {{ $summary['overspent'] ? 'over' : 'remaining' }}
                                        @endif
                                    </span>
                                </td>
                                <td class="px-3 py-2">
                                    <div class="h-2 rounded-full bg-zinc-200 dark:bg-zinc-700" role="progressbar"
                                         aria-label="{{ $summary['category'] }} {{ $summary['isInvestment'] ? 'goal progress' : 'budget used' }}" aria-valuemin="0" aria-valuemax="100"
                                         aria-valuenow="{{ $summary['barPercent'] }}"
                                         aria-valuetext="{{ $summary['isInvestment'] ? $summary['percent'] . '% of goal reached' : ($summary['percent'] === null ? 'Over budget with no limit' : $budgetUsageLabel . ' used') }}">
                                        <div class="h-2 rounded-full {{ $budgetBar }}" style="width: {{ $summary['barPercent'] }}%"></div>
                                    </div>
                                    <span class="mt-1 block text-xs {{ $budgetTone }}">
                                        {{ $summary['isInvestment'] ? $summary['percent'] . '% of goal' : ($summary['percent'] === null ? 'Over budget' : $budgetUsageLabel . ' used') }}
                                    </span>
                                </td>
                            @endif
                            @if ($showProjected)
                                <td class="px-3 py-2 whitespace-nowrap"><x-budget-forecast :summary="$summary" :column="true" /></td>
                            @endif
                            <td class="px-3 py-2 text-right whitespace-nowrap space-x-3">
                                <button type="button" wire:click="edit({{ $budget->id }})" class="app-row-action">Edit</button>
                                <button type="button" wire:click="confirmDelete({{ $budget->id }})"
                                        wire:loading.attr="disabled" wire:target="confirmDelete"
                                        class="app-row-action app-row-action-danger">Delete</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $showActual ? ($showProjected ? 6 : 5) : 4 }}" class="px-4 py-8 text-center text-sm text-zinc-600 dark:text-zinc-400">No budgets defined for this period.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="divide-y divide-app-border md:hidden">
            @forelse ($budgetRows as $row)
                @php
                    $budget = $row['budget'];
                    $summary = $row['summary'];
                    $budgetTone = match ($summary['status']) {
                        'near' => 'text-finance-warning',
                        'limit', 'over' => 'text-finance-negative',
                        'goal-short' => 'text-finance-investment',
                        default => 'text-finance-positive',
                    };
                    $budgetBar = match ($summary['status']) {
                        'near' => 'bg-finance-warning',
                        'limit', 'over' => 'bg-finance-negative',
                        'goal-short' => 'bg-finance-investment',
                        default => 'bg-finance-positive',
                    };
                    $budgetUsageLabel = match (true) {
                        $summary['percent'] === null => 'Over limit',
                        $summary['status'] === 'safe' && $summary['percent'] >= 80 => 'Just under 80%',
                        $summary['status'] === 'near' && $summary['percent'] >= 100 => 'Just under 100%',
                        default => $summary['percent'] . '%',
                    };
                @endphp
                <article class="p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <h3 class="font-semibold"><a class="app-link" href="{{ route('transactions', ['type' => 'expense', 'category' => $budget->category_id]) }}" wire:navigate>{{ $summary['category'] }}</a></h3>
                        <span class="text-sm tabular-nums app-muted">{{ \App\Support\Money::format($summary['budget']) }} {{ $summary['isInvestment'] ? 'target' : 'limit' }}</span>
                    </div>
                    @if ($showActual)
                        <div class="mt-2 flex flex-wrap justify-between gap-1 text-sm tabular-nums">
                            <span>{{ \App\Support\Money::format($summary['actual']) }} {{ $showProjected ? 'to date' : ($summary['isInvestment'] ? 'invested' : 'spent') }}</span>
                            <span class="font-medium {{ $budgetTone }}">
                                @if ($summary['isInvestment'])
                                    {{ $summary['goalMet'] ? 'Goal met' : \App\Support\Money::format($summary['remaining']) . ' to goal' }}
                                @elseif ($summary['status'] === 'over')
                                    {{ $summary['percent'] === null ? 'Over limit' : $budgetUsageLabel . ' used' }} · {{ \App\Support\Money::format($summary['over']) }} over
                                @else
                                    {{ $budgetUsageLabel }} used · {{ \App\Support\Money::format($summary['remaining']) }} left
                                @endif
                            </span>
                        </div>
                        <div class="mt-3 h-2 rounded-full bg-zinc-200 dark:bg-zinc-700" role="progressbar" aria-label="{{ $summary['category'] }} {{ $summary['isInvestment'] ? 'goal progress' : 'budget used' }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $summary['barPercent'] }}" aria-valuetext="{{ $summary['isInvestment'] ? $summary['percent'] . '% of goal reached' : ($summary['percent'] === null ? 'Over budget' : $budgetUsageLabel . ' used') }}">
                            <div class="h-2 rounded-full {{ $budgetBar }}" style="width: {{ $summary['barPercent'] }}%"></div>
                        </div>
                    @endif
                    @if ($showProjected)
                        <x-budget-forecast :summary="$summary" />
                    @endif
                    <div class="mt-3 flex gap-4 text-sm"><button type="button" wire:click="edit({{ $budget->id }})" class="app-link inline-flex min-h-11 min-w-11 items-center justify-center">Edit</button><button type="button" wire:click="confirmDelete({{ $budget->id }})" class="inline-flex min-h-11 min-w-11 items-center justify-center font-medium text-rose-700 dark:text-rose-400">Delete</button></div>
                </article>
            @empty
                <p class="app-empty m-4">No budgets for this month. Add a budget or copy one from last month to get started.</p>
            @endforelse
        </div>
    </div>

    {{-- Budget form modal --}}
    <flux:modal
        name="budget-form"
        x-on:open-budget-modal.window="$flux.modal('budget-form').show()"
        x-on:close-budget-modal.window="$flux.modal('budget-form').close()"
        focusable
        class="min-w-0 w-[calc(100vw-2rem)] max-w-xl"
    >
        <div class="space-y-5">
            @php($selectedBudgetIsInvestment = $categories->firstWhere('id', $category_id)?->expense_treatment === \App\Models\Category::TREATMENT_INVESTMENT)
            <div><flux:heading size="lg">{{ $budgetId ? 'Edit budget' : 'New budget' }}</flux:heading><p class="mt-1 text-sm app-muted">Set a spending limit or investment goal for one category.</p></div>
            @if ($editingBudgetSummary && (int) $category_id === $editingBudgetCategoryId && $month === $periodMonth && $year === $periodYear)
                <div class="space-y-2 rounded-xl border border-app-border bg-zinc-50 p-4 text-sm dark:bg-zinc-800/50">
                    <p class="font-semibold">{{ $editingBudgetSummary['category'] }} · {{ $periodLabel }}</p>
                    @foreach (['actual', 'projected'] as $basis)
                        @continue($basis === 'actual' ? !$showActual : !$showProjected)
                        @php($newRemaining = is_numeric($amount) ? \App\Support\Money::normalize($amount) - \App\Support\Money::normalize($editingBudgetSummary[$basis]) : null)
                        <div class="flex flex-wrap justify-between gap-1 tabular-nums">
                            <span>{{ $basis === 'projected' ? 'Projected month-end' : ($showProjected ? 'Actual to date' : 'Month total') }} <strong>{{ \App\Support\Money::format($editingBudgetSummary[$basis]) }}</strong></span>
                            @if ($newRemaining !== null)
                                @if ($selectedBudgetIsInvestment && $newRemaining <= 0)
                                    <strong class="text-finance-positive">Goal met</strong>
                                @else
                                    <strong class="{{ !$selectedBudgetIsInvestment && $newRemaining < 0 ? 'text-rose-700 dark:text-finance-negative' : '' }}">£{{ \App\Support\Money::formatPennies(abs($newRemaining)) }} {{ $selectedBudgetIsInvestment ? 'to goal' : ($newRemaining < 0 ? 'over limit' : 'left') }}</strong>
                                @endif
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
            <form wire:submit.prevent="save" class="space-y-4">
                <div>
                    <label for="budget-category" class="app-form-label">Category</label>
                    <select id="budget-category" wire:model.live="category_id"
                            class="app-field mt-1.5 w-full">
                        <option value="">Select category</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}{{ $category->expense_treatment === \App\Models\Category::TREATMENT_INVESTMENT ? ' · Investment goal' : '' }}</option>
                        @endforeach
                    </select>
                    @error('category_id') <p class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="budget-month" class="app-form-label">Month</label>
                        <select id="budget-month" wire:model.live="month"
                                class="app-field mt-1.5 w-full">
                            @foreach (range(1, 12) as $m)
                                <option value="{{ $m }}">{{ now()->startOfYear()->month($m)->format('F') }}</option>
                            @endforeach
                        </select>
                        @error('month') <p class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="budget-year" class="app-form-label">Year</label>
                        <input id="budget-year" type="number" wire:model.live="year" min="2000" max="2100"
                               class="app-field mt-1.5 w-full"/>
                        @error('year') <p class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div>
                    <label for="budget-amount" class="app-form-label">{{ $selectedBudgetIsInvestment ? 'Monthly target (£)' : 'Monthly limit (£)' }}</label>
                    <input id="budget-amount" type="number" min="{{ $selectedBudgetIsInvestment ? '0.01' : '0' }}" step="0.01" inputmode="decimal" wire:model.live="amount" placeholder="0.00"
                           class="app-field mt-1.5 w-full"/>
                    @error('amount') <p class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror
                </div>

                @error('save') <p class="text-sm text-rose-600" data-action-error role="alert">{{ $message }}</p> @enderror

                <div class="app-form-actions">
                    <flux:modal.close>
                        <button type="button" class="app-button-secondary">
                            Cancel
                        </button>
                    </flux:modal.close>
                    <button type="submit" wire:loading.attr="disabled" wire:target="save"
                            class="app-button-primary">
                        <span wire:loading.remove wire:target="save">{{ $budgetId ? 'Save changes' : 'Add budget' }}</span>
                        <span wire:loading wire:target="save">Saving…</span>
                    </button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal
        name="delete-budget"
        x-on:open-delete-budget-modal.window="$flux.modal('delete-budget').show()"
        x-on:close-delete-budget-modal.window="$flux.modal('delete-budget').close()"
        focusable
        class="max-w-lg"
    >
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Delete budget?</flux:heading>
                <flux:subheading class="mt-2">
                    This permanently deletes the budget{{ $deletingBudgetLabel ? ' for ' . $deletingBudgetLabel : '' }}. Existing transactions are not removed.
                </flux:subheading>
            </div>

            <div class="flex justify-end gap-3">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button variant="danger" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    Delete budget
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
