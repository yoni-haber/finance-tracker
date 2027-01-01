<?php

declare(strict_types=1);

namespace App\Mcp\Reports;

use App\Models\NetWorthEntry;
use App\Models\NetWorthLineItem;
use App\Models\User;
use App\Support\Money;
use App\Support\NetWorthSummary;
use Carbon\CarbonImmutable;
use LengthException;

final readonly class Snapshots
{
    public function __construct(private User $user) {}

    /** @return array<string, mixed> */
    public function overview(CarbonImmutable $today): array
    {
        $summary = NetWorthSummary::forUser($this->user->id, asOf: $today);
        $latest = $summary['latest'];

        return [
            'snapshot' => $latest ? $this->formatAll([$latest])[0] : null,
            'change' => $summary['change'],
            'unavailable' => ['available cash', 'live account balances', 'portfolio performance', 'asset allocation'],
        ];
    }

    /** @return array<string, mixed> */
    public function history(CarbonImmutable $start, CarbonImmutable $end, int $page): array
    {
        $entries = $this->user->netWorthEntries()->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->orderByDesc('date')->offset(($page - 1) * 10)->limit(11)->get();

        // The look-ahead entry is also the baseline for the page's oldest
        // result. Only compare unique, visible labels of the same type.
        $history = $this->formatAll($entries->all());
        $snapshots = [];
        foreach (array_slice($history, 0, 10) as $index => $snapshot) {
            $older = $history[$index + 1] ?? null;
            $snapshot['since'] = $older['as_of'] ?? null;
            $snapshot['net_worth_change'] = $older ? $snapshot['net_worth'] - $older['net_worth'] : null;
            $previous = collect($older['lines'] ?? [])->groupBy(self::lineKey(...));
            foreach (collect($snapshot['lines'] ?? [])->groupBy(self::lineKey(...), preserveKeys: true) as $key => $group) {
                $baseline = $previous->get($key);
                foreach ($group as $i => $line) {
                    $snapshot['lines'][$i]['label_change'] = $line['label'] !== '[withheld]'
                        && $group->count() === 1 && $baseline?->count() === 1
                        ? $line['amount'] - $baseline->firstOrFail()['amount'] : null;
                }
            }
            $snapshots[] = $snapshot;
        }

        return [
            'next_page' => $entries->count() > 10 ? $page + 1 : null,
            'snapshots' => $snapshots,
        ];
    }

    /** @param array<string, mixed> $line */
    private static function lineKey(array $line): string
    {
        return sprintf('%s/%s', $line['type'], $line['label']);
    }

    /**
     * @param array<int, NetWorthEntry> $entries
     * @return list<array{as_of:string, updated_at:?string, assets:int, liabilities:int, net_worth:int, lines:?array<int, array{type:string,label:string,amount:int}>}>
     */
    private function formatAll(array $entries): array
    {
        $lines = $this->user->netWorthLineItems()->whereIn('net_worth_entry_id', array_column($entries, 'id'))
            ->orderBy('id')->limit(201)->get();
        if ($lines->count() > 200) {
            throw new LengthException();
        }
        $grouped = $lines->groupBy('net_worth_entry_id');
        $result = [];
        foreach ($entries as $entry) {
            $items = $grouped->get($entry->id);
            $result[] = [
                'as_of' => $entry->date->toDateString(),
                'updated_at' => $entry->updated_at?->toIso8601String(),
                'assets' => Money::normalize($entry->assets),
                'liabilities' => Money::normalize($entry->liabilities),
                'net_worth' => Money::normalize($entry->net_worth),
                'lines' => $items?->map(static fn (NetWorthLineItem $item): array => [
                    'type' => $item->type, 'label' => Ledger::label($item->category), 'amount' => Money::normalize($item->amount),
                ])->all(),
            ];
        }

        return $result;
    }
}
