<?php

declare(strict_types=1);

namespace App\Mcp\Reports;

use App\Models\Transaction;
use App\Support\Money;
use App\Support\MonthlyFlow;
use App\Support\ReportComparison;
use App\Support\ReportInsights;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use LengthException;

final class Ledger
{
    // Only short, plain labels may leave the app. Never return descriptions,
    // notes, identifiers, URLs or labels containing account numbers.
    public static function label(string $text): string
    {
        return preg_match("/^[\\pL &'.()-]{1,60}$/uD", $text) && !preg_match('/\\pL{25}/u', $text)
            ? $text : '[withheld]';
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @return array<string, mixed>
     */
    public static function totals(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return ['occurrences' => 0, 'totals' => null];
        }

        $totals = MonthlyFlow::ledgerTotals($rows);
        $totals['savings_rate_tenths_percent'] = ReportComparison::savingsRate($totals['savings'], $totals['income']);

        return [
            'occurrences' => $rows->count(),
            'from_recurrence' => $rows->where('is_recurring', true)->count(),
            'uncategorised' => $rows->whereNull('category_id')->count(),
            'totals' => $totals,
        ];
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function flow(Collection $rows, CarbonImmutable $start, CarbonImmutable $end, array $args): array
    {
        $result = self::totals($rows);
        if (($args['group_by'] ?? null) === 'month') {
            $months = $rows->groupBy(fn (Transaction $row): string => $row->date->format('Y-m'));
            for ($date = $start->startOfMonth(); $date <= $end; $date = $date->addMonth()) {
                $key = $date->format('Y-m');
                $result['months'][] = [
                    'start' => max($start, $date)->toDateString(),
                    'end' => min($end, $date->endOfMonth())->toDateString(),
                    'partial' => $date < $start || $date->endOfMonth()->startOfDay() > $end,
                ] + self::totals($months->get($key, collect()));
            }
        }
        if (($args['group_by'] ?? null) === 'category') {
            $groups = $rows->groupBy(ReportInsights::categoryId(...));
            if ($groups->count() > 100) {
                throw new LengthException();
            }
            $result['categories'] = $groups->map(static function (Collection $group): array {
                return ['category' => self::label(ReportInsights::categoryName($group->first()))] + self::totals($group);
            })->values()->all();
        }

        return $result;
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function search(Collection $rows, array $args): array
    {
        $filtered = $rows->filter(static function (Transaction $row) use ($args): bool {
            $amount = abs(Money::normalize($row->amount));

            return (!isset($args['direction']) || $args['direction'] === $row->type)
                && (!isset($args['merchant']) || mb_stripos((string) $row->description, $args['merchant']) !== false)
                && (!isset($args['min_pence']) || $amount >= $args['min_pence'])
                && (!isset($args['max_pence']) || $amount <= $args['max_pence']);
        })->sortBy([['date', 'desc'], ['id', 'desc']]);

        $page = $args['page'] ?? 1;

        return [
            'matches' => $filtered->count(),
            'next_page' => $filtered->count() > $page * 20 ? $page + 1 : null,
            'transactions' => $filtered->forPage($page, 20)->values()->map(self::detail(...))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(Transaction $row): array
    {
        return [
            'date' => $row->date->toDateString(),
            'amount' => Money::normalize($row->amount),
            'direction' => $row->type,
            'treatment' => MonthlyFlow::metric($row) ?? 'transfer',
            'category' => self::label(ReportInsights::categoryName($row)),
            'subcategory' => $row->category?->parent_id ? self::label($row->category->name) : null,
            'recurrence' => $row->is_recurring ? $row->frequency : null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $changes
     * @return list<array<string, mixed>>
     */
    public static function changes(array $changes): array
    {
        return array_map(static fn (array $change): array => [
            'category' => self::label($change['category']),
            'previous' => $change['previous'],
            'current' => $change['current'],
            'change' => $change['change'],
        ], array_slice($changes, 0, 5));
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @return array<string, mixed>
     */
    public static function trends(Collection $rows, CarbonImmutable $through, bool $current): array
    {
        $result = ['rate_unit' => 'tenths of a percent', 'comparison' => $current ? 'matched day, clamped to month end' : 'full months'];
        foreach (['month', 'year'] as $basis) {
            $comparison = ReportComparison::build($rows, $through, $current ? 'actual' : 'projected', $basis);
            if ($basis === 'month') {
                $recurring = $rows->where('is_recurring', true);
                $last = CarbonImmutable::parse($comparison['previousThrough']);
                $before = $recurring->whereBetween('date', [$last->startOfMonth(), $last]);
                $now = $recurring->where('date', '>=', $through->startOfMonth());
                $result['recurring_spending_changes'] = $comparison['previous'] && $comparison['current']
                    ? self::changes(ReportInsights::categoryChanges($before, $now)) : null;
            }
            $result['current'] = $comparison['current'];
            $result['spending_averages'] = $comparison['averages'];
            $result[$basis] = $comparison['basis'] !== $basis ? null : [
                'through' => $comparison['previousThrough'],
                'previous' => $comparison['previous'],
                'largest_spending_changes' => self::changes($comparison['changes']),
            ];
        }

        return $result;
    }
}
