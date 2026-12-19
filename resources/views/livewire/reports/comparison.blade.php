@php
    use App\Support\Money;
    $previous = $comparison['previous'];
    $current = $comparison['current'];
@endphp
@if ($current && $previous)
    <section class="app-card min-w-0 p-4 max-[23rem]:p-3 sm:p-5" aria-labelledby="comparison-heading">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="comparison-heading" class="text-lg font-semibold">{{ $compareWith === 'year' ? 'Year-on-year' : 'Month-on-month' }}</h2>
            <p class="text-sm app-muted">{{ $comparison['previousLabel'] }} vs {{ $comparison['currentLabel'] }}</p>
        </div>
        <div class="mt-3 overflow-x-auto max-[23rem]:-mx-1.5">
            <table class="finance-comparison w-full text-right text-xs tabular-nums sm:text-sm">
                <thead class="app-muted">
                    <tr>
                        <th class="text-left font-medium"><span class="sr-only">Measure</span></th>
                        @foreach (['previous','current'] as $period)
                            <th class="py-2 pl-2 {{ $period === 'current' ? 'font-semibold text-app-ink' : 'font-medium' }}">{{ \Carbon\CarbonImmutable::parse($comparison[$period . 'Through'])->format('M Y') }}</th>
                        @endforeach
                        <th class="py-2 pl-2 font-medium">Change</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-app-border border-t border-app-border">
                    @foreach (['income' => 'Income', 'spending' => 'Spending', 'invested' => 'Invested', 'savings' => 'Savings', 'rate' => 'Savings rate'] as $key => $label)
                        @php
                            $delta = isset($previous[$key], $current[$key]) ? $current[$key] - $previous[$key] : null;
                            $impact = $key === 'spending' ? -$delta : $delta;
                            $tone = match (true) {
                                !$delta => 'app-muted',
                                $key === 'invested' => 'text-finance-investment',
                                $impact > 0 => 'text-finance-positive',
                                default => 'text-finance-negative',
                            };
                        @endphp
                        <tr data-finance="{{ $key === 'rate' ? 'savings' : $key }}">
                            <th scope="row" class="finance-ink py-3 text-left font-semibold">{{ $label }}</th>
                            @foreach ([$previous, $current] as $month)
                                <td data-figure="comparison-{{ $key }}-{{ $loop->index }}" class="whitespace-nowrap py-3 pl-2 {{ $loop->first ? 'app-muted' : 'font-semibold' }}">
                                    {{ $key === 'rate' ? ($month[$key] === null ? '—' : number_format($month[$key] / 10, 1) . '%') : Money::displayPennies($month[$key]) }}
                                </td>
                            @endforeach
                            <td data-figure="change-{{ $key }}" class="whitespace-nowrap py-3 pl-2 font-semibold {{ $tone }}">
                                @if ($delta === null)
                                    —
                                @elseif ($key === 'rate')
                                    {{ ($delta > 0 ? '+' : '') . number_format($delta / 10, 1) }} <abbr class="no-underline" title="percentage points">pp</abbr>
                                @else
                                    {{ Money::displayPennies($delta, true) }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if (isset($previous['rate'], $current['rate']))
            <p class="mt-2 text-xs app-muted">Savings rate changes are in percentage points (pp).</p>
        @endif
    </section>
@endif
