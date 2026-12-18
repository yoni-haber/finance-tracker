<div class="space-y-5">
    <x-page-header title="Reports" period-key="reports">
        <x-slot:filters>
            <div role="group" aria-label="Report controls" class="grid w-full gap-3 @min-[24rem]/page-header:grid-cols-[4fr_5fr] @min-[36rem]/page-header:grid-cols-[auto_auto] @min-[46rem]/page-header:gap-5">
                <div class="min-w-0 @min-[46rem]/page-header:flex @min-[46rem]/page-header:items-center @min-[46rem]/page-header:gap-2">
                    <label for="report-range" class="mb-1.5 block text-xs font-medium app-muted @min-[36rem]/page-header:sr-only @min-[46rem]/page-header:not-sr-only @min-[46rem]/page-header:shrink-0 @min-[46rem]/page-header:text-sm">Time range</label>
                    <select id="report-range" wire:model.live="range" class="app-field app-filter-select w-full text-sm max-sm:!pr-8">
                        @foreach ($rangeOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-0 @min-[46rem]/page-header:flex @min-[46rem]/page-header:items-center @min-[46rem]/page-header:gap-2">
                    <label for="report-mode" class="mb-1.5 block text-xs font-medium app-muted @min-[36rem]/page-header:sr-only @min-[46rem]/page-header:not-sr-only @min-[46rem]/page-header:shrink-0 @min-[46rem]/page-header:text-sm">Transaction data</label>
                    <select id="report-mode" wire:model.live="transactionMode" class="app-field app-filter-select w-full text-sm max-sm:!pr-8">
                        @if ($reportPeriod->isCurrentMonth())
                            <option value="actual">Actual to date</option>
                        @endif
                        <option value="projected">{{ $past ? 'Month total' : 'Projected month-end' }}</option>
                        <option value="recorded">Recorded entries only</option>
                    </select>
                </div>
            </div>
        </x-slot:filters>
        <x-slot:description>
            {{ match ($transactionMode) {
                'actual' => 'Includes recurring transactions through today, ' . today()->format('j M') . '.',
                'recorded' => 'Saved entries only. Recurring schedules are not expanded.',
                default => 'Includes schedules through ' . $reportPeriod->startOfMonth()->endOfMonth()->format('j M Y') . '.',
            } }}
        </x-slot:description>
    </x-page-header>

    @include('livewire.reports.month')

    <section aria-labelledby="report-summary-heading">
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="report-summary-heading" class="text-lg font-semibold">At a glance</h2>
            <span class="text-sm app-muted">{{ $chartData['labels'][0] }} – {{ last($chartData['labels']) }}</span>
        </div>
        <div class="grid grid-cols-1 gap-3 min-[23rem]:grid-cols-2 xl:grid-cols-4">
            @foreach (['income' => 'Income', 'spending' => 'Spending', 'invested' => 'Invested', 'savings' => 'Savings'] as $key => $label)
                <div class="app-card finance-panel min-w-0 p-3 sm:p-4" data-finance="{{ $key }}">
                    <p class="finance-ink text-sm font-semibold">{{ $label }}</p>
                    <p data-figure="range-{{ $key }}" class="mt-1 break-words text-xl font-semibold tracking-tight tabular-nums sm:text-2xl {{ $insights[$key] < 0 ? 'text-finance-negative' : 'finance-ink' }}">
                        {{ \App\Support\Money::displayPennies($insights[$key]) }}
                    </p>
                    @if ($key !== 'income')
                        @php($rate = $insights[$key === 'invested' ? 'investmentRate' : $key . 'Rate'])
                        <p data-figure="rate-{{ $key }}" class="mt-1 text-xs app-muted">{{ $rate === null ? 'No income for a rate' : $rate . '% of income' }}</p>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    @include('livewire.reports.comparison')

    <section class="app-card min-w-0 p-4 sm:p-6" aria-labelledby="cash-flow-heading">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div><h2 id="cash-flow-heading" class="text-lg font-semibold">Cash flow over time</h2><p class="mt-1 text-pretty text-sm app-muted">Savings are what’s left after spending and investing.</p></div>
        </div>
        @if ($insights['income'] !== 0 || $insights['spending'] !== 0 || $insights['invested'] !== 0 || $insights['savings'] !== 0)
            <p class="mt-1 text-sm app-muted">Select a chart point or a figure in the table to see its transactions.</p>
            <div class="mt-6 h-72 sm:h-80"><canvas id="incomeVsExpensesChart" wire:ignore data-chart-data='@json($chartData)' role="img" aria-label="Monthly income, spending, investing, and savings chart" aria-describedby="cash-flow-data"></canvas></div>
        @else
            <div class="app-empty mt-6">No transactions in this range. <a href="{{ route('transactions') }}" class="app-link">Add a transaction</a> to start your reports.</div>
        @endif
        <details wire:ignore.self id="cash-flow-data" class="mt-1 text-sm">
            <summary class="app-link min-h-11 cursor-pointer py-3">View monthly cash flow data</summary>
            <div class="mt-2 overflow-x-auto">
                <table class="app-chart-data-table divide-y divide-app-border">
                    <thead>
                        <tr>
                            <th class="py-2 text-left">Month</th>
                            @foreach (['Income', 'Spending', 'Invested', 'Savings'] as $label)
                                <th class="py-2 text-right">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-app-border">
                        @foreach ($chartData['labels'] as $index => $label)
                            <tr data-flow-month="{{ $index }}">
                                <th scope="row" class="py-2 text-left font-medium">{{ $label }}</th>
                                @if (!in_array($label, $chartData['availableMonths'], true))
                                    <td colspan="4" class="text-center app-muted">No entries</td>
                                @else
                                    @foreach (['income', 'spending', 'invested', 'savings'] as $metric)
                                        <td class="text-right tabular-nums">
                                            <button type="button" class="app-link min-h-11 underline decoration-dotted" data-flow-metric="{{ $metric }}"
                                                    data-report-figure wire:click="inspect('{{ count($chartData['labels']) - $index - 1 }}', '{{ $metric }}')">
                                                <span class="sr-only">{{ $label }} {{ $metric }} </span>{{ \App\Support\Money::displayPennies(\App\Support\Money::normalize($chartData[$metric][$index])) }}
                                            </button>
                                        </td>
                                    @endforeach
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
        @include('livewire.reports.averages')
    </section>

    <div class="grid gap-5 xl:grid-cols-2 has-[details[open]]:items-start has-[[aria-expanded=true]]:items-start">
        @include('livewire.reports.category-changes')

        <section class="app-card min-w-0 p-4 sm:p-6" aria-labelledby="budgets-heading">
            <h2 id="budgets-heading" class="text-lg font-semibold">Spending budget performance</h2>
            <p class="mt-1 text-sm app-muted">{{ match ($transactionMode) {
                'actual' => 'Spending in budgeted categories through today.',
                'recorded' => 'Saved entries in budgeted categories for the selected months.',
                default => $past ? 'Spending in budgeted categories includes recurring transactions.' : 'Budgeted spending includes the forecast for ' . str_replace(' ', "\u{00A0}", $reportPeriod->label()) . '.',
            } }}</p>
            @if ($budgetData['hasBudgets'])
                <div class="relative mt-5 h-64 sm:h-88"><div class="absolute inset-0"><canvas id="budgetPerformanceChart" wire:ignore data-chart-data='@json($budgetData)' role="img" aria-label="Monthly planned budget and spending chart" aria-describedby="budget-data"></canvas></div></div>
                <details wire:ignore.self id="budget-data" class="mt-1 text-sm"><summary class="app-link min-h-11 cursor-pointer py-3">View monthly budget data</summary><div class="mt-2 overflow-x-auto"><table class="app-chart-data-table divide-y divide-app-border"><thead><tr><th class="py-2 text-left">Month</th><th class="py-2 text-right">Planned</th><th class="py-2 text-right">Spending</th></tr></thead><tbody class="divide-y divide-app-border">@foreach ($budgetData['labels'] as $index => $label)<tr><td class="py-2">{{ $label }}</td><td class="py-2 text-right tabular-nums">{{ \App\Support\Money::format($budgetData['planned'][$index]) }}</td><td class="py-2 text-right tabular-nums">{{ \App\Support\Money::format($budgetData['spent'][$index]) }}</td></tr>@endforeach</tbody></table></div></details>
            @else
                <div class="app-empty mt-4">No spending budgets in this range. <a href="{{ route('budgets') }}" class="app-link">Set a budget</a> to compare plans with spending.</div>
            @endif
        </section>
    </div>

    <section class="app-card p-4 sm:p-6" aria-labelledby="net-worth-heading">
        <h2 id="net-worth-heading" class="text-lg font-semibold">Net worth over time</h2>
        <p class="mt-1 text-sm app-muted">Snapshots in the selected time range.</p>
        @if ($snapshot && $snapshot['latest'])
            @php($change = $snapshot['change'])
            <div class="mt-4 flex flex-wrap items-start gap-x-12 gap-y-4 border-y border-app-border py-4">
                <div>
                    <p class="text-sm app-muted">Latest net worth · {{ $snapshot['latest']->date->format('j M Y') }}</p>
                    <p data-figure="net-worth" class="mt-1 text-2xl font-semibold tabular-nums {{ $snapshot['latest']->net_worth < 0 ? 'text-finance-negative' : 'text-finance-positive' }}">{{ \App\Support\Money::displayPennies(\App\Support\Money::normalize($snapshot['latest']->net_worth)) }}</p>
                </div>
                @if ($change)
                    <div class="min-w-0 flex-1 basis-[26rem]">
                        <p class="text-sm app-muted">Change since {{ $change['since'] }}</p>
                        <dl class="mt-2 flex flex-col gap-x-8 gap-y-2 text-sm sm:flex-row sm:flex-wrap">
                            @foreach (['assets' => 'Assets', 'liabilities' => 'Liabilities', 'netWorth' => 'Net worth'] as $key => $label)
                                <div class="flex flex-wrap items-baseline justify-between gap-x-2 sm:block">
                                    <dt class="text-xs app-muted">{{ $label }}</dt>
                                    <dd class="font-medium tabular-nums sm:mt-1">
                                        <x-snapshot-change :change="$change" :metric="$key" />
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endif
            </div>
        @endif
        @if ($netWorthChartData['labels'])
            <div class="mt-6 grid gap-8 xl:grid-cols-3">
                @foreach (['assets' => 'Assets', 'liabilities' => 'Liabilities', 'netWorth' => 'Net worth'] as $key => $label)
                    <article class="min-w-0" aria-labelledby="net-worth-{{ $key }}-heading">
                        <h3 id="net-worth-{{ $key }}-heading" class="font-semibold">{{ $label }}</h3>
                        <div class="relative mt-4 h-64"><canvas id="{{ $key === 'netWorth' ? 'netWorthChart' : $key . 'Chart' }}" wire:ignore data-chart-data='@json($netWorthChartData)' role="img" aria-label="{{ $label }} over time" aria-describedby="net-worth-data"></canvas></div>
                    </article>
                @endforeach
            </div>
            <details wire:ignore.self id="net-worth-data" class="mt-1 text-sm"><summary class="app-link min-h-11 cursor-pointer py-3">View net worth data</summary><div class="mt-2 overflow-x-auto"><table class="app-chart-data-table divide-y divide-app-border"><thead><tr><th class="py-2 text-left">Date</th><th class="py-2 text-right">Assets</th><th class="py-2 text-right">Liabilities</th><th class="py-2 text-right">Net worth</th></tr></thead><tbody class="divide-y divide-app-border">@foreach ($netWorthChartData['labels'] as $index => $label)<tr><td class="py-2">{{ $label }}</td><td class="py-2 text-right tabular-nums">{{ \App\Support\Money::format($netWorthChartData['assets'][$index]) }}</td><td class="py-2 text-right tabular-nums">{{ \App\Support\Money::format($netWorthChartData['liabilities'][$index]) }}</td><td class="py-2 text-right tabular-nums">{{ $netWorthChartData['netWorth'][$index] < 0 ? '−' : '' }}{{ \App\Support\Money::format(abs($netWorthChartData['netWorth'][$index])) }}</td></tr>@endforeach</tbody></table></div></details>
        @else
            <div class="app-empty mt-6">No snapshots in this range. <a href="{{ route('net-worth') }}" class="app-link">Add a snapshot</a> to start tracking.</div>
        @endif
    </section>
    @include('livewire.reports.transactions')
</div>
