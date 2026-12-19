@php
    use App\Support\Money;
    $averages = $comparison['averages'];
    $available = $averages[12]['count'];
@endphp
<div class="mt-5 border-t border-app-border pt-4">
    <h3 class="font-semibold">Average monthly spending</h3>
    @if ($available)
        <dl class="mt-3 grid gap-3 sm:grid-cols-3">
            @foreach ($averages as $window => $average)
                <div class="flex items-baseline justify-between gap-2 sm:block">
                    <dt class="text-sm app-muted">Last {{ $window }} months</dt>
                    <dd class="text-right sm:mt-1 sm:text-left">
                        <span data-figure="average-{{ $window }}" class="font-semibold tabular-nums">{{ $average['amount'] === null ? '—' : Money::displayPennies($average['amount']) }}</span>
                        @if ($average['count'] < $window)
                            <span class="block text-xs app-muted">{{ $average['count'] }} of {{ $window }} months</span>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-xs app-muted">{{ $reportPeriod->startOfMonth()->isFuture() ? 'Previous months with entries, including projections.' : 'Completed calendar months with entries only.' }}</p>
        @if ($transactionMode !== 'actual' && $comparison['current'])
            @php($difference = $comparison['current']['spending'] - $averages[12]['amount'])
            <p class="finance-context mt-2 text-sm">{{ $transactionMode === 'projected' ? ($past ? 'Total' : 'Projected') : 'Recorded' }} spending {{ $reportPeriod->isCurrentMonth() ? 'this month' : 'in ' . $reportPeriod->label() }} is
                <strong class="{{ $difference > 0 ? 'text-finance-negative' : ($difference < 0 ? 'text-finance-positive' : 'app-muted') }}">{{ $difference === 0 ? 'in line with' : Money::displayPennies(abs($difference)) . ($difference > 0 ? ' above' : ' below') }}</strong>
                the average for {{ $available }} previous {{ \Illuminate\Support\Str::plural('month', $available) }} in the last year.</p>
        @endif
    @else
        <p class="mt-2 text-sm app-muted">No completed months with data yet.</p>
    @endif
</div>
