@php
    use App\Support\Money;

    $previous = $comparison['previous'];
    $current = $comparison['current'];
    $previousLabel = $comparison['previousLabel'];
    $currentLabel = $comparison['currentLabel'];
    $basis = match ($transactionMode) {
        'actual' => 'Actual to date',
        'recorded' => 'Recorded entries only',
        default => $past ? 'Month total' : 'Projected month-end',
    };
@endphp
<section @if ($current) data-finance="{{ $current['savings'] < 0 ? 'spending' : 'savings' }}" @endif
         class="app-card finance-panel finance-summary grid grid-cols-1 items-center gap-x-4 gap-y-2 p-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:p-5" aria-labelledby="month-heading">
    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
        <h2 id="month-heading" class="text-lg font-semibold">{{ $reportPeriod->isCurrentMonth() ? 'This month' : $reportPeriod->label() }}</h2>
        <p class="text-sm app-muted">{{ $currentLabel }} · {{ $basis }}</p>
    </div>
    <div class="col-span-full min-w-0 [overflow-wrap:anywhere]" aria-live="polite">
        @if ($current)
            @php
                $savings = $current['savings'];
                $result = match ($transactionMode) {
                    'actual' => $savings < 0 ? 'shortfall to date' : 'saved to date',
                    'recorded' => $savings < 0 ? 'recorded shortfall' : 'recorded savings',
                    default => ($past ? '' : 'projected ') . ($savings < 0 ? 'shortfall' : 'savings'),
                };
            @endphp
            <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                <div class="flex flex-wrap items-baseline gap-x-2 text-sm font-medium">
                    <strong data-figure="savings" data-figure-value="{{ $savings }}" class="finance-ink text-3xl leading-tight tracking-tight">{{ Money::displayPennies(abs($savings)) }}</strong>
                    {{ $result }}
                </div>
                @if ($previous)
                    @php
                        $savingChange = $savings - $previous['savings'];
                    @endphp
                    <div class="finance-context text-sm">
                        <strong data-figure="savings-change" @class(['mr-1 text-base', 'text-finance-positive' => $savingChange > 0, 'text-finance-negative' => $savingChange < 0])>{{ Money::displayPennies($savingChange, true) }}</strong>
                        @if (($previous['savings'] < 0) !== ($savings < 0))
                            compared with {{ $previous['savings'] < 0 ? 'a shortfall' : 'savings' }} of {{ Money::displayPennies(abs($previous['savings'])) }} in {{ $previousLabel }}
                        @else
                            vs {{ $previousLabel }}
                        @endif
                    </div>
                @endif
            </div>
            @if ($previous)
                @php
                    $spendingChange = $current['spending'] - $previous['spending'];
                    $drivers = array_slice($categoryChanges, 0, 2);
                    $incomeChange = $current['income'] - $previous['income'];
                    $investedChange = $current['invested'] - $previous['invested'];
                @endphp
                @if ($spendingChange || $incomeChange || $investedChange)
                    <p class="finance-context mt-1 text-sm leading-relaxed">
                        @if ($spendingChange)
                            Spending is <strong class="{{ $spendingChange > 0 ? 'text-finance-negative' : 'text-finance-positive' }}">{{ Money::displayPennies(abs($spendingChange)) }} {{ $spendingChange > 0 ? 'higher' : 'lower' }}</strong>, with the biggest changes in
                            @foreach ($drivers as $row)
                                {{ $row['category'] }} <strong class="{{ $row['change'] > 0 ? 'text-finance-negative' : 'text-finance-positive' }}">({{ Money::displayPennies($row['change'], true) }})</strong>{{ $loop->last ? '.' : ' and' }}
                            @endforeach
                        @endif
                        @if ($incomeChange)
                            Income {{ $incomeChange > 0 ? 'rose' : 'fell' }} by <strong class="{{ $incomeChange > 0 ? 'text-finance-positive' : 'text-finance-negative' }}">{{ Money::displayPennies(abs($incomeChange)) }}</strong>{{ $investedChange ? ' and' : '.' }}
                        @endif
                        @if ($investedChange)
                            {{ $incomeChange ? 'investments' : 'Investments' }} {{ $investedChange > 0 ? 'rose' : 'fell' }} by <strong class="text-finance-investment">{{ Money::displayPennies(abs($investedChange)) }}</strong>.
                        @endif
                    </p>
                @endif
            @else
                <p class="mt-1 text-sm app-muted">No entries for {{ $previousLabel }} to compare with.</p>
            @endif
        @else
            <p class="text-sm app-muted">No transactions for {{ $currentLabel }} in this view.</p>
        @endif
    </div>
    @if ($comparison['hasYear'])
        <div class="mt-2 sm:col-start-2 sm:row-start-1 sm:mt-0 sm:flex sm:items-center sm:gap-3">
            <label for="report-comparison" class="app-form-label mb-1.5 block whitespace-nowrap sm:mb-0">Compare with</label>
            <select id="report-comparison" class="app-field w-full sm:w-auto" wire:model.live="compareWith">
                <option value="month">Previous month</option>
                <option value="year">Same month last year</option>
            </select>
        </div>
    @endif
</section>
