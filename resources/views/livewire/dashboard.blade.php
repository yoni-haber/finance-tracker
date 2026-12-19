<div class="flex flex-col gap-5">
    @php
        $newTransactionUrl = route('transactions', ['new' => 1]);
        $uncategorised = \App\Models\Transaction::FILTER_UNCATEGORISED;
        $metrics = ['income' => ['Income', $income], 'spending' => ['Spending', $spending], 'invested' => ['Invested', $invested]];
    @endphp
    <x-page-header title="Dashboard" period-key="dashboard" :period-label="$periodLabel . ' overview'">
        <x-create-action label="New transaction" :href="$newTransactionUrl" wire:navigate data-new-transaction />
    </x-page-header>

    <section aria-label="Monthly summary" class="app-card finance-panel monthly-summary tabular-nums" data-finance="{{ $savings < 0 ? 'spending' : 'savings' }}">
        <div class="min-w-0 self-center @container">
            <h2 class="font-medium">{{ $showProjected ? 'Projected month-end' : 'Month-end' }} {{ $savings < 0 ? 'shortfall' : 'savings' }}</h2>
            <p data-figure="savings" class="monthly-remainder finance-ink">
                {{ $savings < 0 ? '−' : '' }}{{ \App\Support\Money::format(ltrim($savings, '-')) }}
            </p>
            @if ($showActual && $showProjected)
                <p class="mt-2 text-sm">
                    <span class="app-muted">{{ $actuals['savings'] < 0 ? 'Shortfall' : 'Savings' }} to date</span>
                    <span data-figure="actual-savings" class="ml-1 font-semibold {{ $actuals['savings'] < 0 ? 'text-finance-negative' : 'text-finance-savings' }}">{{ $actuals['savings'] < 0 ? '−' : '' }}£{{ \App\Support\Money::formatPennies(abs($actuals['savings'])) }}</span>
                </p>
            @endif
            <p class="mt-1 text-sm app-muted">After spending and investments.</p>
        </div>
        <div class="min-w-0">
            <table class="w-full text-right text-sm" aria-label="Monthly cash flow">
                <thead class="app-muted">
                    <tr>
                        <th scope="col" class="text-left"><span class="sr-only">Cash flow</span></th>
                        @if ($showActual)<th scope="col" class="pb-2 pl-2 font-medium">{{ $showProjected ? 'Actual to date' : 'Month total' }}</th>@endif
                        @if ($showProjected)<th scope="col" class="pb-2 pl-2 font-medium">Projected</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-app-border">
                    @foreach ($metrics as $key => [$label, $projected])
                        <tr data-finance="{{ $key }}">
                            <th scope="row" class="finance-ink py-2 text-left font-semibold">{{ $label }}</th>
                            @if ($showActual)
                                <td data-figure="actual-{{ $key }}" class="py-2 pl-2 font-semibold sm:text-base {{ $actuals[$key] < 0 ? 'text-finance-negative' : '' }}">{{ $actuals[$key] < 0 ? '−' : '' }}£{{ \App\Support\Money::formatPennies(abs($actuals[$key])) }}</td>
                            @endif
                            @if ($showProjected)
                                <td data-figure="projected-{{ $key }}" class="py-2 pl-2 sm:text-base {{ $showActual ? 'finance-context' : 'font-semibold' }} {{ $projected < 0 ? 'text-finance-negative' : '' }}">{{ $projected < 0 ? '−' : '' }}{{ \App\Support\Money::format(ltrim($projected, '-')) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($showProjected)
                <p class="mt-1 text-pretty text-xs app-muted">{{ $showActual ? 'Actuals include recurring entries through today. ' : '' }}Projections include the full month’s schedule.</p>
            @endif
        </div>
    </section>

    <div class="grid grid-cols-1 gap-5 md:grid-cols-2 md:grid-rows-[auto_1fr]">
        <section class="app-card min-w-0 px-4 py-3 sm:px-6 sm:py-4" aria-labelledby="dashboard-attention-heading">
            <h2 id="dashboard-attention-heading" class="flex min-h-11 items-center text-lg font-semibold tracking-tight">Needs attention</h2>
            <div class="divide-y divide-app-border text-sm">
                @if ($uncategorisedCount)
                    <a href="{{ route('transactions', ['category' => $uncategorised]) }}" wire:navigate
                       class="group flex min-h-11 items-center justify-between gap-3 py-3">
                        <span>
                            <span class="block font-medium">{{ $uncategorisedCount }} uncategorised {{ \Illuminate\Support\Str::plural('transaction', $uncategorisedCount) }}</span>
                            <span class="app-muted text-xs">{{ $periodLabel }}</span>
                        </span>
                        <span class="app-link group-hover:underline">Categorise</span>
                    </a>
                @endif
                @foreach ($pendingImports as $import)
                    <a href="{{ $import->isParsed() ? route('statements.review', $import->id) : route('statements.import', ['import' => $import->id]) }}" wire:navigate
                       class="group flex min-h-11 items-center justify-between gap-3 py-3">
                        <span class="min-w-0">
                            <span class="block font-medium">{{ $import->isParsed() ? 'Statement ready for review' : 'Statement processing' }}</span>
                            <span class="block truncate text-xs app-muted">{{ $import->original_filename }}</span>
                        </span>
                        <span class="app-link shrink-0 group-hover:underline">{{ $import->isParsed() ? 'Review' : 'View status' }}</span>
                    </a>
                @endforeach
                @foreach ($budgetHighlights as $summary)
                    @php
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
                        $budgetUsageLabel = $summary['status'] === 'near' && $summary['percent'] === 100
                            ? 'Just under 100%'
                            : $summary['percent'] . '%';
                    @endphp
                    <div wire:key="highlight-{{ $summary['category_id'] }}" class="py-3">
                        <div class="flex flex-wrap justify-between gap-x-2 gap-y-1">
                            <a class="app-link inline-flex min-h-10 items-center font-medium [overflow-wrap:anywhere]" href="{{ route('transactions', ['type' => 'expense', 'category' => $summary['category_id']]) }}" wire:navigate>{{ $summary['category'] }}</a>
                            @if ($showActual)
                                <span class="font-semibold tabular-nums {{ $budgetTone }}">
                                    @if ($summary['isInvestment'])
                                        {{ \App\Support\Money::format($summary['remaining']) }} short of goal
                                    @elseif ($summary['status'] === 'over')
                                        {{ $summary['percent'] === null ? 'Over limit' : $budgetUsageLabel . ' used' }} · {{ \App\Support\Money::format($summary['over']) }} over
                                    @else
                                        {{ $budgetUsageLabel }} used · {{ \App\Support\Money::format($summary['remaining']) }} left
                                    @endif
                                </span>
                            @else
                                <span class="app-muted">{{ \App\Support\Money::format($summary['budget']) }} limit</span>
                            @endif
                        </div>
                        @if ($showActual)
                            <p class="mt-1 text-xs app-muted">{{ \App\Support\Money::format($summary['actual']) }} of {{ \App\Support\Money::format($summary['budget']) }} {{ $summary['isInvestment'] ? 'invested' : 'spent' }}{{ $showProjected ? ' to date' : '' }}</p>
                            <div class="mt-2 h-1.5 rounded-full bg-[#e8eee6] dark:bg-[#314539]" role="progressbar" aria-label="{{ $summary['category'] }} {{ $summary['isInvestment'] ? 'goal progress' : 'budget used' }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $summary['barPercent'] }}" aria-valuetext="{{ $summary['isInvestment'] ? $summary['percent'] . '% of goal reached' : ($summary['percent'] === null ? 'Over budget with no limit' : $budgetUsageLabel . ' used') }}">
                                <div class="h-1.5 rounded-full {{ $budgetBar }}" style="--progress: {{ $summary['barPercent'] }}%"></div>
                            </div>
                        @endif
                        @if ($showProjected && $summary['projected'] !== $summary['actual'])
                            <x-budget-forecast :summary="$summary" />
                        @endif
                    </div>
                @endforeach
                @if ($flaggedBudgetCount)
                    <a class="app-link flex min-h-11 items-center" href="{{ route('budgets') }}" wire:navigate>
                        {{ $flaggedBudgetCount > $budgetHighlights->count() ? "View all {$flaggedBudgetCount} flagged budgets" : 'View all budgets' }}
                    </a>
                @else
                    <p class="py-3 app-muted">
                        @if (!$uncategorisedCount && $pendingImports->isEmpty())
                            No transactions or statements to review.
                        @endif
                        @if ($hasBudgets)
                            No budgets need attention for {{ $periodLabel }}.
                        @else
                            No budgets for this period. <a class="app-link" href="{{ route('budgets') }}" wire:navigate>Set budgets</a>
                        @endif
                    </p>
                @endif
            </div>
        </section>

        {{-- Keep the payment-to-notes gap independent of the number of alerts. --}}
        <div class="contents gap-5 md:row-span-2 md:grid md:grid-rows-[auto_1fr]">
            <section class="app-card min-w-0 px-4 py-3 sm:px-6 sm:py-4" aria-labelledby="dashboard-upcoming-heading">
                <div class="flex flex-wrap items-center justify-between gap-x-3">
                    <h2 id="dashboard-upcoming-heading" class="text-lg font-semibold tracking-tight">Upcoming payments</h2>
                    <a class="app-link inline-flex min-h-11 items-center text-sm" href="{{ route('upcoming-payments') }}" wire:navigate>View all</a>
                </div>
                @forelse ($upcomingPayments as $item)
                    @php $payment = $item['plan']; $due = $item['due']; @endphp
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 py-3 text-sm {{ $loop->first ? '' : 'border-t border-app-border' }}">
                        <div class="min-w-0 [overflow-wrap:anywhere]">
                            <p class="font-medium">{{ $payment->name }}</p>
                            <p class="mt-1 text-xs app-muted">
                                <span class="{{ $due->isBefore(today()) ? 'font-semibold text-finance-negative' : ($due->isToday() ? 'font-semibold text-finance-warning' : '') }}">{{ $payment->dueLabel($due) }}</span>
                                · {{ $due->format('j M Y') }} · {{ $payment->frequencyLabel() }}
                            </p>
                        </div>
                        <span class="font-semibold tabular-nums text-finance-negative">{{ \App\Support\Money::format($payment->amount) }}</span>
                    </div>
                @empty
                    <p class="py-3 text-sm app-muted">No payment plans yet. <a class="app-link" href="{{ route('upcoming-payments') }}" wire:navigate>Add a payment</a></p>
                @endforelse
                @if ($upcomingPayments->isNotEmpty())
                    <p class="pb-1 text-xs app-muted">Based on today, including overdue payments. Reminders don’t affect monthly totals.</p>
                @endif
            </section>

            @auth
                <livewire:dashboard-notes :key="'dashboard-notes'" />
            @endauth
        </div>

        <section class="app-card min-w-0 p-5 sm:p-6" aria-labelledby="dashboard-activity-heading">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 id="dashboard-activity-heading" class="text-lg font-semibold tracking-tight">{{ $showActual ? 'Recent activity' : 'Scheduled activity' }}</h2>
                    <p class="mt-1 text-sm app-muted">{{ $showActual ? 'Recorded entries in ' . $periodLabel . ($showProjected ? ' through today' : '') : 'First scheduled transactions in ' . $periodLabel }}</p>
                </div>
                <a class="app-link inline-flex min-h-11 shrink-0 items-center text-sm" href="{{ route('transactions') }}" wire:navigate>All activity</a>
            </div>
            @forelse ($recentTransactions as $transaction)
                <div class="flex items-center justify-between gap-3 border-b border-[#e4e9e1] py-3 last:border-b-0 dark:border-[#304038]">
                    <div class="min-w-0">
                        <p class="truncate text-sm font-medium">{{ $transaction->description ?: ($transaction->category?->name ?? 'Transaction') }}</p>
                        <p class="mt-0.5 text-xs app-muted [overflow-wrap:anywhere]">{{ $transaction->date->format('j M') }} · {{ $transaction->category?->name ?? 'Uncategorised' }}</p>
                    </div>
                    <span class="finance-ink shrink-0 text-sm font-semibold tabular-nums" data-finance="{{ \App\Support\MonthlyFlow::metric($transaction) ?? 'savings' }}">{{ $transaction->type === \App\Models\Transaction::TYPE_INCOME ? '+' : '−' }}{{ \App\Support\Money::format($transaction->amount) }}</span>
                </div>
            @empty
                <p class="mt-6 rounded-xl bg-[#f4f7f2] px-5 py-8 text-center text-sm app-muted dark:bg-[#26362b]">{{ $showActual ? 'No recorded transactions for this period yet.' : 'No transactions scheduled for this period.' }} <a class="app-link" href="{{ $newTransactionUrl }}" wire:navigate>Add one</a> to get started.</p>
            @endforelse
        </section>
    </div>

    <div class="grid gap-5 xl:grid-cols-[minmax(0,1.6fr)_minmax(320px,1fr)]">
        <section class="app-card flex min-w-0 flex-col p-5 sm:p-6" aria-labelledby="dashboard-trend-heading">
            <div class="flex items-start justify-between gap-4">
                <div class="min-w-0 flex-1">
                    <h2 id="dashboard-trend-heading" class="text-lg font-semibold tracking-tight">Cash flow trend</h2>
                    <p class="mt-1 text-sm app-muted">Six months ending {{ $periodLabel }}. {{ $showProjected ? 'Current and future months use month-end projections.' : '' }}</p>
                </div>
                <a class="app-link inline-flex min-h-11 shrink-0 items-center whitespace-nowrap text-sm" href="{{ route('reports') }}" wire:navigate>Explore reports</a>
            </div>
            @if (collect($trend['income'])->merge($trend['spending'])->merge($trend['invested'])->merge($trend['savings'])->contains(fn ($value) => (float) $value !== 0.0))
                <div class="relative mt-6 min-h-64 max-h-80 flex-1">
                    <div class="absolute inset-0">
                        <canvas id="dashboardTrendChart" wire:ignore data-chart-data='@json($trend)' role="img" aria-label="Monthly income, spending, investing, and savings trend" aria-describedby="dashboard-trend-data"></canvas>
                    </div>
                </div>
            @else
                <p class="mt-6 rounded-xl bg-[#f4f7f2] px-5 py-10 text-center text-sm app-muted dark:bg-[#26362b]">
                    No cash flow data for these months yet. <a class="app-link" href="{{ $newTransactionUrl }}" wire:navigate>Add a transaction</a> to get started.
                </p>
            @endif
            <details id="dashboard-trend-data" class="mt-2 text-sm">
                <summary class="app-link min-h-11 cursor-pointer py-3">View chart data</summary>
                <div class="mt-3 overflow-x-auto">
                    <table class="app-chart-data-table text-sm tabular-nums">
                        <thead><tr class="border-b border-[#e4e9e1] dark:border-[#304038]"><th scope="col" class="py-2 text-left">Month</th><th scope="col" class="py-2 text-right">Income</th><th scope="col" class="py-2 text-right">Spending</th><th scope="col" class="py-2 text-right">Invested</th><th scope="col" class="py-2 text-right">Savings</th></tr></thead>
                        <tbody class="divide-y divide-[#edf0ea] dark:divide-[#304038]">
                            @foreach ($trend['labels'] as $index => $label)
                                <tr><th scope="row" class="py-2 text-left font-medium">{{ $label }}</th><td class="py-2 text-right">{{ \App\Support\Money::format($trend['income'][$index]) }}</td><td class="py-2 text-right">{{ \App\Support\Money::format($trend['spending'][$index]) }}</td><td class="py-2 text-right">{{ \App\Support\Money::format($trend['invested'][$index]) }}</td><td class="py-2 text-right">{{ \App\Support\Money::format($trend['savings'][$index]) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        </section>

        <section class="app-card min-w-0 p-5 sm:p-6" aria-labelledby="dashboard-spending-heading">
            <h2 id="dashboard-spending-heading" class="text-lg font-semibold tracking-tight">{{ $showActual ? 'Where spending went' : 'Projected spending' }}</h2>
            <p class="mt-1 text-sm app-muted">Spending by category for {{ $periodLabel }}</p>
            @if ($spendingCategoryBreakdown->isEmpty())
                <p class="mt-6 rounded-xl bg-zinc-50 px-5 py-10 text-center text-sm app-muted dark:bg-zinc-800">{{ $showActual ? 'No spending recorded for this period.' : 'No spending scheduled for this period.' }}</p>
            @else
                <div class="mt-4 overflow-x-auto" x-data="{ expanded: false }">
                    <table class="w-full text-sm tabular-nums" aria-labelledby="dashboard-spending-heading">
                        <thead>
                            <tr class="text-xs app-muted">
                                <th scope="col" class="py-2 text-left font-medium">Category</th>
                                @if ($showActual)<th scope="col" class="py-2 pl-2 text-right font-medium">{{ $showProjected ? 'To date' : 'Total' }}</th>@endif
                                @if ($showProjected)<th scope="col" class="py-2 pl-2 text-right font-medium">Projected</th>@endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-app-border">
                            @foreach ($spendingCategoryBreakdown as $category)
                                <tr @if ($loop->iteration > 5) x-show="expanded" x-cloak @endif>
                                    <th scope="row" class="py-1 text-left font-medium [overflow-wrap:anywhere]">
                                        <a class="app-link inline-flex min-h-10 items-center [overflow-wrap:anywhere]" href="{{ route('transactions', ['type' => 'expense', 'category' => $category['category_id'] ?? $uncategorised]) }}" wire:navigate>{{ $category['category'] }}</a>
                                    </th>
                                    @if ($showActual)<td data-figure="actual-category-{{ $category['category_id'] }}" class="py-1 pl-2 text-right font-semibold">{{ \App\Support\Money::format($category['actual']) }}</td>@endif
                                    @if ($showProjected)<td data-figure="projected-category-{{ $category['category_id'] }}" class="py-1 pl-2 text-right {{ $showActual ? 'finance-context' : 'font-semibold' }}">{{ \App\Support\Money::format($category['total']) }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($spendingCategoryBreakdown->count() > 5)
                        <button type="button" class="app-link mt-2 min-h-11 text-sm" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded.toString()" x-text="expanded ? 'Show top five' : 'View all category data'">View all category data</button>
                    @endif
                </div>
            @endif
        </section>
    </div>
</div>
