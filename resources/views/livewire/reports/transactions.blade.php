@php
    use App\Support\Money;
@endphp
<flux:modal data-report-detail name="report-transactions" class="max-w-2xl" x-on:report-detail-open.window="$flux.modal('report-transactions').show()">
    @if ($detail)
        <div wire:key="detail-{{ $detail['label'] }}-{{ $detail['metric'] }}-{{ $detail['category'] }}">
            <flux:heading size="lg" level="2">{{ $detail['category'] ?? ucfirst($detail['metric']) }} · {{ $detail['label'] }}</flux:heading>
            <p class="mt-1 text-sm app-muted">{{ match ($transactionMode) {
                'actual' => 'Actual to date', 'recorded' => 'Recorded entries only', default => 'Includes scheduled transactions',
            } }}</p>
            <dl class="my-4 divide-y divide-app-border">
                @foreach ($detail['totals'] as $metric => $total)
                    @if ($detail['metric'] === 'savings' || $detail['metric'] === $metric)
                        <div class="flex items-baseline justify-between gap-3 py-2 {{ $detail['metric'] === $metric ? 'font-semibold' : 'text-sm' }}" data-finance="{{ $metric }}">
                            <dt class="finance-context">{{ ucfirst($metric) }}</dt>
                            <dd class="tabular-nums {{ $total < 0 ? 'text-finance-negative' : 'finance-ink' }}">{{ Money::displayPennies($total) }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
            <ul class="max-h-[48dvh] divide-y divide-app-border overflow-y-auto border-y border-app-border" tabindex="0" aria-label="Transactions included in this figure">
                @forelse ($detail['entries'] as $entry)
                    @php($metric = \App\Support\MonthlyFlow::metric($entry))
                    <li class="flex items-baseline justify-between gap-3 py-3 text-sm">
                        <div class="min-w-0 [overflow-wrap:anywhere]">
                            <p class="font-medium">{{ $entry->description ?: ($entry->category?->name ?? 'Transaction') }}</p>
                            <p class="mt-1 text-xs app-muted">{{ $entry->date->format('j M Y') }} · {{ $entry->category?->name ?? 'Uncategorised' }}{{ $entry->getAttribute('projected') ? ' · Recurring' : '' }}</p>
                        </div>
                        <div class="text-right">
                            <span class="whitespace-nowrap font-semibold tabular-nums {{ match ($metric) { 'income' => 'text-finance-positive', 'invested' => 'text-finance-investment', default => 'text-finance-negative' } }}">
                                {{ $metric === 'income' ? '+' : '−' }}{{ Money::format($entry->amount) }}
                            </span>
                            @if ($detail['metric'] === 'savings')<p class="text-xs app-muted">{{ ucfirst($metric) }}</p>@endif
                        </div>
                    </li>
                @empty
                    <li class="py-4 text-sm app-muted">No transactions for this figure.</li>
                @endforelse
            </ul>
            <div class="mt-4 flex justify-end">
                <flux:modal.close><button type="button" class="app-button-secondary">Back to report</button></flux:modal.close>
            </div>
        </div>
    @endif
</flux:modal>
