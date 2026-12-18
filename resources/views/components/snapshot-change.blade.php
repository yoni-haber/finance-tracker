@props(['change', 'metric' => 'netWorth'])
@php
    ['amount' => $amount, 'percent' => $percent] = $change[$metric];
    $impact = $metric === 'liabilities' ? -$amount : $amount;
@endphp
<span data-change="{{ $metric }}" @class(['font-medium tabular-nums', 'text-finance-positive' => $impact > 0, 'text-finance-negative' => $impact < 0, 'app-muted' => $impact === 0])>
    {{ \App\Support\Money::displayPennies($amount, true) }}
    @if ($percent !== null)
        <span class="whitespace-nowrap">({{ $percent < 0 ? '−' : ($percent > 0 ? '+' : '') }}{{ number_format(abs($percent), 2) }}%)</span>
    @endif
</span>
