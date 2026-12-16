<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class CashFlowSeries
{
    /**
     * @return array{labels: list<string>, income: list<float>, spending: list<float>, invested: list<float>, savings: list<float>}
     */
    public static function endingAt(int $userId, int $month, int $year, int $monthsCount, bool $projected = true): array
    {
        $endMonth = CarbonImmutable::createFromFormat('!Y-n', $year . '-' . $month);
        assert($endMonth instanceof CarbonImmutable);

        $firstMonth = $endMonth->subMonths($monthsCount - 1);
        $transactions = $projected
            ? TransactionReport::projectedForRange($userId, $firstMonth->startOfMonth(), $endMonth->endOfMonth())
            : TransactionReport::recordedForRange($userId, $firstMonth->startOfMonth(), $endMonth->endOfMonth());

        return self::fromTransactions($transactions, $endMonth, $monthsCount);
    }

    /**
     * @param Collection<int, Transaction> $transactions
     * @return array{labels: list<string>, income: list<float>, spending: list<float>, invested: list<float>, savings: list<float>}
     */
    public static function fromTransactions(Collection $transactions, CarbonImmutable $endMonth, int $monthsCount): array
    {
        $transactionsByMonth = $transactions->groupBy(fn (Transaction $transaction): string => $transaction->date->format('Y-m'));

        $series = [
            'labels' => [],
            'income' => [],
            'spending' => [],
            'invested' => [],
            'savings' => [],
        ];

        for ($offset = $monthsCount - 1; $offset >= 0; $offset--) {
            $period = $endMonth->subMonths($offset);
            $totals = MonthlyFlow::totals($transactionsByMonth->get($period->format('Y-m'), collect()));
            $series['labels'][] = $period->format('M Y');
            $series['income'][] = (float) ($totals['income'] / 100);
            $series['spending'][] = (float) ($totals['spending'] / 100);
            $series['invested'][] = (float) ($totals['invested'] / 100);
            $series['savings'][] = (float) ($totals['savings'] / 100);
        }

        return $series;
    }
}
