@props(['summary', 'column' => false])

@php
    $balance = $summary['projectedBalancePennies'];
    $investment = $summary['isInvestment'];
@endphp
<div class="tabular-nums {{ $column ? 'text-right' : 'mt-3 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-sm' }}">
    <span class="font-medium {{ $investment ? 'text-finance-investment' : 'finance-context' }}">
        @unless ($column)<span class="app-muted">Projected</span>@endunless
        {{ \App\Support\Money::format($summary['projected']) }}
    </span>
    <span class="{{ $column ? 'block text-xs' : '' }} {{ $summary['projectedOverspent'] ? 'font-semibold text-finance-warning' : 'app-muted' }}">
        @if ($investment && $balance <= 0)
            Goal met
        @elseif ($balance === 0)
            At limit
        @else
            £{{ \App\Support\Money::formatPennies(abs($balance)) }} {{ $investment ? 'to goal' : ($summary['projectedOverspent'] ? 'over limit' : 'left') }}
        @endif
    </span>
</div>
