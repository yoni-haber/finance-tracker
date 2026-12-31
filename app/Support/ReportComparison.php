<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class ReportComparison
{
    /**
     * The input covers the previous twelve calendar months and the current
     * reporting period. Only the comparison gets a matching partial cutoff.
     *
     * @param Collection<int, Transaction> $transactions
     * @return array<string, mixed>
     */
    public static function build(Collection $transactions, CarbonImmutable $through, string $mode, string $compareWith): array
    {
        $month = $through->startOfMonth();
        $groups = $transactions->groupBy(fn (Transaction $row): string => $row->date->format('M Y'));
        $cutoff = static fn (CarbonImmutable $start): CarbonImmutable => $mode === 'actual'
            ? $start->day(min($through->day, $start->daysInMonth))->endOfDay()
            : $start->endOfMonth();

        $lastYear = $cutoff($month->subYear());
        $yearRows = $groups->get($lastYear->format('M Y'), collect())->where('date', '<=', $lastYear);
        $year = $compareWith === 'year' && $yearRows->isNotEmpty();
        $previousEnd = $year ? $lastYear : $cutoff($month->subMonth());
        $previous = $year ? $yearRows : $groups->get($previousEnd->format('M Y'), collect())->where('date', '<=', $previousEnd);
        $current = $groups->get($month->format('M Y'), collect());
        $changes = $current->isEmpty() || $previous->isEmpty() ? [] : ReportInsights::categoryChanges($previous, $current);

        // Keep calendar windows fixed. A month with income but no spending
        // contributes zero, while a month without records has no observation.
        $windows = [3, 6, 12];
        $averages = [];
        $sum = 0;
        $count = 0;
        foreach (range(1, max($windows)) as $offset) {
            $rows = $groups->get($month->subMonths($offset)->format('M Y'));
            if ($rows !== null) {
                $sum += MonthlyFlow::totals($rows)['spending'];
                $count++;
            }
            if (in_array($offset, $windows, true)) {
                $averages[$offset] = ['count' => $count, 'amount' => $count ? (int) round($sum / $count) : null];
            }
        }

        return [
            'availableMonths' => $groups->keys()->all(),
            'hasYear' => $yearRows->isNotEmpty(),
            'basis' => $year ? 'year' : 'month',
            'previousThrough' => $previousEnd->toDateString(),
            'currentThrough' => $through->toDateString(),
            'previousLabel' => self::label($previousEnd),
            'currentLabel' => self::label($through),
            'previous' => self::totals($previous),
            'current' => self::totals($current),
            'averages' => $averages,
            'changes' => $changes,
        ];
    }

    public static function label(CarbonImmutable $through): string
    {
        if ($through->isEndOfMonth()) {
            return $through->format('M Y');
        }

        return ($through->day === 1 ? '' : '1–') . $through->format('j M Y');
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @return array<string, int|null>|null
     */
    private static function totals(Collection $rows): ?array
    {
        if ($rows->isEmpty()) {
            return null;
        }

        $totals = MonthlyFlow::totals($rows);
        // Tenths of a percentage point so the displayed rates reconcile.
        $totals['rate'] = self::savingsRate($totals['savings'], $totals['income']);

        return $totals;
    }

    public static function savingsRate(int $savings, int $income): ?int
    {
        return $income > 0 ? (int) round($savings * 1000 / $income) : null;
    }
}
