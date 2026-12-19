<div class="space-y-3 sm:space-y-5">
    <x-page-header title="Budgets" period-key="budgets">
        <x-create-action label="New budget" wire:click="openModal" />
    </x-page-header>
    <div class="grid gap-3 min-[54rem]:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
        @foreach ([
            ['Budgeted spending', $budgetTotals['planned'], $budgetTotals['spent'], $budgetTotals['projected'], false],
            ['Investment goals', $investmentTotals['target'], $investmentTotals['invested'], $investmentTotals['projected'], true],
        ] as [$heading, $limit, $actual, $projected, $investment])
            <section class="app-card finance-panel min-w-0 p-3 sm:p-5" data-finance="{{ $investment ? 'invested' : 'spending' }}" aria-label="{{ $heading }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="finance-ink text-base sm:text-lg font-semibold">{{ $heading }}</h2>
                    <span data-figure="{{ $heading }}-limit" class="text-sm font-semibold tabular-nums app-muted">£{{ \App\Support\Money::formatPennies($limit) }} {{ $investment ? 'target' : 'planned' }}</span>
                </div>
                <dl class="mt-3 grid grid-cols-[1fr_auto_auto] max-[23rem]:grid-cols-[1fr_auto] items-baseline gap-x-3 text-sm tabular-nums">
                    @foreach (['actual' => $actual, 'projected' => $projected] as $basis => $value)
                        @continue($basis === 'actual' ? !$showActual : !$showProjected)
                        @php
                            $balance = $limit - $value;
                            $tone = match (true) {
                                $investment && $balance > 0 => 'text-finance-investment',
                                !$investment && $balance < 0 => $basis === 'actual' ? 'text-finance-negative' : 'text-finance-warning',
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
                            <dd data-figure="{{ $heading }}-{{ $basis }}" class="text-right text-base sm:text-lg {{ $basis === 'projected' && $showActual ? 'finance-context font-medium' : 'finance-ink font-semibold' }}">{{ $value < 0 ? '−' : '' }}£{{ \App\Support\Money::formatPennies(abs($value)) }}</dd>
                            <dd data-figure="{{ $heading }}-{{ $basis }}-balance" class="text-right font-medium max-[23rem]:col-span-full {{ $tone }}">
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
    <div class="app-card @container/budgets overflow-hidden">

        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-app-border p-4 sm:p-5">
            <div class="min-w-0 flex-1 basis-80">
                <h2 class="font-semibold">Budget progress</h2>
                <p class="mt-1 text-sm app-muted">
                    @if ($filterCategory)
                        Monthly totals include all categories.
                        <button type="button" class="app-link ml-1 inline-flex min-h-10 items-center" wire:click="$set('filterCategory', null)">Clear filter</button>
                    @elseif ($showActual && $showProjected)
                        Bars show progress through today. Projections include scheduled payments.
                    @elseif ($showProjected)
                        Projections include all scheduled transactions for {{ $periodLabel }}.
                    @else
                        Final totals include all recurring entries for {{ $periodLabel }}.
                    @endif
                </p>
            </div>
            <div class="flex w-full items-center justify-between gap-2 @min-[20rem]/budgets:gap-3 @min-[28rem]/budgets:gap-4 @min-[48rem]/budgets:w-auto" data-budget-controls>
                <button type="button" wire:click="copyFromPreviousMonth" wire:loading.attr="disabled" wire:target="copyFromPreviousMonth" class="app-link inline-flex min-h-11 shrink-0 items-center justify-center gap-2 text-sm @max-[22rem]/budgets:text-xs @max-[20rem]/budgets:max-w-[5.25rem] @max-[20rem]/budgets:leading-tight" title="Copy budgets from {{ $previousPeriodLabel }} into {{ $periodLabel }}">
                    <flux:icon.document-duplicate class="hidden size-4 @min-[28rem]/budgets:block" aria-hidden="true" />
                    <span wire:loading.remove wire:target="copyFromPreviousMonth">Copy previous month</span>
                    <span wire:loading wire:target="copyFromPreviousMonth">Copying…</span>
                </button>
                {{-- Keep the native picker and let the selected name wrap on narrow screens. --}}
                <div class="app-field app-filter-select relative flex min-w-0 flex-1 items-center justify-between gap-2 focus-within:ring-2 focus-within:ring-emerald-600 @max-[22rem]/budgets:px-2 @min-[48rem]/budgets:w-56 @min-[48rem]/budgets:flex-none">
                    <span aria-hidden="true" class="min-w-0 [overflow-wrap:anywhere]">{{ $categories->firstWhere('id', $filterCategory)?->name ?? 'All categories' }}</span>
                    <flux:icon.chevron-down class="size-4 shrink-0 app-muted" aria-hidden="true" />
                    <select wire:model.live="filterCategory" aria-label="Filter budgets by category" class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
                        <option value="">All categories</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}{{ $category->expense_treatment === \App\Models\Category::TREATMENT_INVESTMENT ? ' · Investment goal' : '' }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        {{-- Budgets table --}}
        <div class="hidden overflow-x-auto @min-[47rem]/budgets:block" role="region" aria-label="Budget progress for {{ $periodLabel }}" tabindex="0">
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
                        <tr wire:key="budget-row-{{ $budget->category_id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                            <td class="px-3 py-2 font-medium text-app-ink"><a class="app-link inline-flex min-h-10 items-center [overflow-wrap:anywhere]" href="{{ route('transactions', ['type' => 'expense', 'category' => $budget->category_id]) }}" wire:navigate>{{ $budget->category->name }}</a>@if ($summary['isInvestment']) <span class="finance-tag ml-1" data-finance="invested">Investment goal</span>@endif</td>
                            <td class="px-3 py-2 text-right tabular-nums app-muted">{{ \App\Support\Money::format($summary['budget']) }}</td>
                            @if ($showActual)
                                <td class="px-3 py-2 text-right whitespace-nowrap tabular-nums">
                                    <span class="font-semibold">{{ \App\Support\Money::format($summary['actual']) }}</span>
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
                                        <div class="h-2 rounded-full {{ $budgetBar }}" style="--progress: {{ $summary['barPercent'] }}%"></div>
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
                                <button type="button" wire:click="edit({{ $budget->id }})" aria-label="Edit {{ $budget->category->name }} budget" class="app-row-action">Edit</button>
                                <button type="button" wire:click="confirmDelete({{ $budget->id }})" aria-label="Delete {{ $budget->category->name }} budget"
                                        wire:loading.attr="disabled" wire:target="confirmDelete"
                                        class="app-row-action app-row-action-danger">Delete</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $showActual ? ($showProjected ? 6 : 5) : 4 }}" class="px-4 py-8 text-center text-sm text-zinc-600 dark:text-zinc-400">{{ $filterCategory ? 'No budget for this category in ' . $periodLabel . '.' : 'No budgets defined for this period.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="divide-y divide-app-border @min-[47rem]/budgets:hidden">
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
                <article wire:key="budget-mobile-{{ $budget->category_id }}" class="p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <h3 class="font-semibold"><a class="app-link inline-flex min-h-10 items-center [overflow-wrap:anywhere]" href="{{ route('transactions', ['type' => 'expense', 'category' => $budget->category_id]) }}" wire:navigate>{{ $summary['category'] }}</a></h3>
                        <span class="text-sm tabular-nums {{ $summary['isInvestment'] ? 'text-finance-investment' : 'app-muted' }}">{{ \App\Support\Money::format($summary['budget']) }} {{ $summary['isInvestment'] ? 'target' : 'limit' }}</span>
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
                            <div class="h-2 rounded-full {{ $budgetBar }}" style="--progress: {{ $summary['barPercent'] }}%"></div>
                        </div>
                    @endif
                    @if ($showProjected)
                        <x-budget-forecast :summary="$summary" />
                    @endif
                    <div class="mt-3 flex gap-4 text-sm"><button type="button" wire:click="edit({{ $budget->id }})" aria-label="Edit {{ $budget->category->name }} budget" class="app-link inline-flex min-h-11 min-w-11 items-center justify-center">Edit</button><button type="button" wire:click="confirmDelete({{ $budget->id }})" aria-label="Delete {{ $budget->category->name }} budget" class="app-link inline-flex min-h-11 min-w-11 items-center justify-center font-medium text-rose-700 dark:text-rose-400">Delete</button></div>
                </article>
            @empty
                <p class="app-empty m-4">{{ $filterCategory ? 'No budget for this category in ' . $periodLabel . '.' : 'No budgets for this month. Add a budget or copy one from last month to get started.' }}</p>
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
            @php($selectedBudgetIsInvestment = ($categories->isEmpty() ? $newCategoryTreatment : $categories->firstWhere('id', $category_id)?->expense_treatment) === \App\Models\Category::TREATMENT_INVESTMENT)
            <div><flux:heading size="lg">{{ $budgetId ? 'Edit budget' : 'New budget' }}</flux:heading>@if ($categories->isNotEmpty())<p class="mt-1 text-sm app-muted">Set a spending limit or investment goal for one category.</p>@endif</div>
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
                                    <strong class="{{ !$selectedBudgetIsInvestment && $newRemaining < 0 ? 'text-finance-negative' : '' }}">£{{ \App\Support\Money::formatPennies(abs($newRemaining)) }} {{ $selectedBudgetIsInvestment ? 'to goal' : ($newRemaining < 0 ? 'over limit' : 'left') }}</strong>
                                @endif
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
            <form wire:submit="{{ $categories->isEmpty() ? 'createCategory' : 'save' }}" class="space-y-4">
                @if ($categories->isEmpty())
                    <fieldset wire:key="budget-new-category" class="space-y-2">
                        <legend class="font-medium">Create your first budget category</legend>
                        <p class="text-sm app-muted">Your budget details will stay here when you create the category.</p>
                        <label for="budget-category-name" class="app-form-label">Category name</label>
                        <input id="budget-category-name" class="app-field w-full" wire:model="newCategoryName" placeholder="e.g. Groceries" maxlength="255">
                        @error('newCategoryName') <p class="app-form-error" data-action-error role="alert">{{ $message }}</p> @enderror
                        <label for="budget-category-kind" class="app-form-label">Budget type</label>
                        <select id="budget-category-kind" class="app-field w-full" wire:model.live="newCategoryTreatment">
                            <option value="spending">Spending limit</option>
                            <option value="investment">Investment goal</option>
                        </select>
                        @error('newCategoryTreatment') <p class="app-form-error" role="alert">{{ $message }}</p> @enderror
                    </fieldset>
                @else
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
                @endif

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
                    @if ($categories->isEmpty())
                        <button type="submit" wire:loading.attr="disabled" class="app-button-primary">Create category</button>
                    @else
                    <button type="submit" wire:loading.attr="disabled" wire:target="save"
                            class="app-button-primary">
                        <span wire:loading.remove wire:target="save">{{ $budgetId ? 'Save changes' : 'Add budget' }}</span>
                        <span wire:loading wire:target="save">Saving…</span>
                    </button>
                    @endif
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
