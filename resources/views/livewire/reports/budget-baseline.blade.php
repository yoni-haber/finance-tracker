@use(App\Support\Money)

<section class="app-card p-4 sm:p-6" aria-labelledby="budget-baseline-heading">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="budget-baseline-heading" class="text-lg font-semibold">Budget baseline</h2>
        <a class="app-button-secondary text-sm" href="{{ route('reports.transactions.export', ['range' => $range, 'mode' => $transactionMode]) }}">Download completed months CSV</a>
    </div>
    @if ($baseline['months'])
        <p class="mt-1 text-sm app-muted">
            Using {{ count($baseline['months']) }} of {{ $baseline['completedMonths'] }} completed months in this range with income, spending or investment activity.
            {{ $transactionMode === 'projected' ? 'Includes scheduled recurring entries.' : 'Uses recorded entries only.' }}
        </p>

        <dl class="mt-5 grid grid-cols-2 gap-4 xl:grid-cols-4">
            @foreach (['income' => 'Income', 'spending' => 'Spending', 'surplus' => 'Surplus before investing', 'remainder' => 'Cash left after investing'] as $key => $label)
                <div class="min-w-0 rounded-xl bg-zinc-50 p-3 dark:bg-zinc-800">
                    <dt class="text-xs app-muted">Median monthly {{ strtolower($label) }}</dt>
                    <dd class="mt-1 break-words text-lg font-semibold tabular-nums">{{ $baseline['median'][$key] < 0 ? '−' : '' }}£{{ Money::formatPennies(abs($baseline['median'][$key])) }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-sm app-muted">Spending and investments exceeded income in {{ $baseline['deficitMonths'] }} of {{ count($baseline['months']) }} months. Cash left is calculated from transactions and includes money moved to savings.</p>

        <details class="mt-5 text-sm">
            <summary class="cursor-pointer font-medium">View completed months</summary>
            <div class="mt-2 overflow-x-auto">
                <table class="app-chart-data-table divide-y divide-app-border">
                    <thead><tr>
                        <th scope="col" class="py-2 text-left">Month</th>
                        @foreach (['Income', 'Spending', 'Surplus before investing', 'Invested', 'Cash left'] as $label)
                            <th scope="col" class="py-2 text-right">{{ $label }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody class="divide-y divide-app-border">
                        @foreach (array_reverse($baseline['months']) as $month)
                            <tr>
                                <th scope="row" class="py-2 text-left font-normal">{{ $month['label'] }}</th>
                                @foreach (['income', 'spending', 'surplus', 'invested', 'remainder'] as $key)
                                    <td class="py-2 text-right tabular-nums">{{ $month[$key] < 0 ? '−' : '' }}£{{ Money::formatPennies(abs($month[$key])) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>

        @if ($baseline['categories'])
            <details class="mt-4 text-sm">
                <summary class="cursor-pointer font-medium">View spending by category</summary>
                <p class="mt-2 app-muted">Averages include £0 for months with no spending in that category.</p>
                <div class="mt-2 overflow-x-auto">
                    <table class="app-chart-data-table divide-y divide-app-border">
                        <thead><tr>
                            <th scope="col" class="py-2 text-left">Category</th>
                            <th scope="col" class="py-2 text-right">Monthly average</th>
                            <th scope="col" class="py-2 text-right">Highest month</th>
                        </tr></thead>
                        <tbody class="divide-y divide-app-border">
                            @foreach ($baseline['categories'] as $category)
                                <tr>
                                    <th scope="row" class="py-2 text-left font-normal">
                                        @if ($category['id'] !== null)
                                            <a class="app-link" href="{{ route('transactions', ['scope' => 'all', 'type' => 'expense', 'category' => $category['id']]) }}" wire:navigate>{{ $category['name'] }}</a>
                                        @else
                                            {{ $category['name'] }}
                                        @endif
                                    </th>
                                    <td class="py-2 text-right tabular-nums">{{ Money::format(Money::fromPennies($category['average'])) }}</td>
                                    <td class="py-2 text-right tabular-nums">
                                        {{ Money::format(Money::fromPennies($category['peak'])) }} <span class="block text-xs app-muted">{{ $category['peakMonth'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    @else
        <p class="app-empty mt-4">No completed months with income, spending or investment activity in this range.</p>
    @endif
</section>
