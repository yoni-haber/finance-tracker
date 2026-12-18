@php
    use App\Support\Money;
    $groups = [
        'Biggest increases' => array_values(array_filter($categoryChanges, fn ($row) => $row['change'] > 0)),
        'Biggest decreases' => array_values(array_filter($categoryChanges, fn ($row) => $row['change'] < 0)),
    ];
@endphp
<section class="app-card min-w-0 p-4 max-[23rem]:p-3 sm:p-6" aria-labelledby="category-changes-heading"
         x-data="{ expanded: false }" wire:key="changes-{{ $compareWith }}-{{ $transactionMode }}">
    <h2 id="category-changes-heading" class="text-lg font-semibold">Where spending changed</h2>
    @if ($categoryChanges)
        <p class="mt-1 text-sm app-muted">{{ $comparison['previousLabel'] }} vs {{ $comparison['currentLabel'] }}</p>
        @foreach ($groups as $heading => $rows)
            @if ($rows)
                <h3 class="mt-5 text-sm font-semibold {{ $rows[0]['change'] > 0 ? 'text-finance-negative' : 'text-finance-positive' }}">{{ $heading }}</h3>
                <div class="mt-1 overflow-x-auto">
                    <table class="w-full text-right text-xs tabular-nums sm:text-sm">
                        <thead class="app-muted">
                            <tr>
                                <th class="py-2 text-left font-medium">Category</th>
                                <th class="pl-2 font-medium">Previous</th>
                                <th class="pl-2 font-medium">Current</th>
                                <th class="w-1/4 pl-2 pr-1 font-medium">Change</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-app-border border-t border-app-border">
                            @foreach ($rows as $row)
                                <tr @if ($loop->index >= 3) x-show="expanded" x-cloak @endif>
                                    <th scope="row" class="min-w-16 py-2 text-left font-medium [overflow-wrap:anywhere]">{{ $row['category'] }}</th>
                                    @foreach (['previous', 'current'] as $period)
                                        <td class="whitespace-nowrap pl-2">
                                            @if ($row[$period] !== 0)
                                                <button type="button" class="app-link min-h-11 underline decoration-dotted {{ $period === 'previous' ? 'text-app-muted' : 'font-semibold' }}"
                                                        data-report-figure wire:click="inspect('{{ $period }}', 'spending', {{ $row['category_id'] }})"
                                                        aria-label="{{ $row['category'] }} · {{ $comparison[$period . 'Label'] }} · {{ Money::displayPennies($row[$period]) }}">
                                                    {{ Money::displayPennies($row[$period]) }}
                                                </button>
                                            @else
                                                £0.00
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="whitespace-nowrap pl-2 pr-1 font-semibold {{ $row['change'] > 0 ? 'text-finance-negative' : 'text-finance-positive' }}">
                                        {{ Money::displayPennies($row['change'], true) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endforeach
        @if (count($groups['Biggest increases']) > 3 || count($groups['Biggest decreases']) > 3)
            <button type="button" class="app-link mt-2 min-h-11 text-sm" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded"
                    x-text="expanded ? 'Show top changes' : 'View all changes'">View all changes</button>
        @endif
    @else
        <p class="app-empty mt-4">{{ $comparison['current'] && $comparison['previous'] ? 'No spending changes between these periods.' : 'Two periods with entries are needed to compare spending.' }}</p>
    @endif
</section>
