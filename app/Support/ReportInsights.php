<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class ReportInsights
{
    /**
     * @param array{labels: list<string>, income: list<float>, spending: list<float>, invested: list<float>, savings: list<float>} $series
     * @return array{income: int, spending: int, invested: int, savings: int, spendingRate: int|null, investmentRate: int|null, savingsRate: int|null}
     */
    public static function summary(array $series): array
    {
        $income = self::sumSeries($series['income']);
        $spending = self::sumSeries($series['spending']);
        $invested = self::sumSeries($series['invested']);
        $savings = self::sumSeries($series['savings']);

        return [
            'income' => $income,
            'spending' => $spending,
            'invested' => $invested,
            'savings' => $savings,
            'spendingRate' => $income > 0 ? (int) round($spending * 100 / $income) : null,
            'investmentRate' => $income > 0 ? (int) round($invested * 100 / $income) : null,
            'savingsRate' => $income > 0 ? (int) round($savings * 100 / $income) : null,
        ];
    }

    public static function categoryId(Transaction $transaction): int
    {
        return $transaction->category->parent_id ?? $transaction->category_id ?? Transaction::FILTER_UNCATEGORISED;
    }

    /**
     * @param Collection<int, Transaction> $previous
     * @param Collection<int, Transaction> $current
     * @return list<array{category: string, category_id: int, current: int, previous: int, change: int}>
     */
    public static function categoryChanges(Collection $previous, Collection $current): array
    {
        $totals = [];
        foreach (['previous' => $previous, 'current' => $current] as $period => $transactions) {
            foreach ($transactions as $transaction) {
                if (MonthlyFlow::metric($transaction) !== 'spending') {
                    continue;
                }
                $id = self::categoryId($transaction);
                $totals[$id] ??= [
                    'category' => self::categoryName($transaction),
                    'category_id' => $id,
                    'previous' => 0,
                    'current' => 0,
                ];
                $totals[$id][$period] += TransactionImpact::expensePennies($transaction);
            }
        }

        $changes = [];
        foreach ($totals as $row) {
            $delta = $row['current'] - $row['previous'];
            if ($delta !== 0) {
                $changes[] = $row + ['change' => $delta];
            }
        }
        usort($changes, static fn (array $a, array $b): int => abs($b['change']) <=> abs($a['change'])
            ?: strcasecmp($a['category'], $b['category']));

        return $changes;
    }

    /**
     * @param Collection<int, Transaction> $transactions Already scoped to the report's cutoff and recurrence mode.
     * @return array{labels: list<string>, planned: list<float>, spent: list<float>, hasBudgets: bool}
     */
    public static function budgets(int $userId, Collection $transactions, CarbonImmutable $endMonth, int $monthsCount): array
    {
        $firstMonth = $endMonth->subMonths($monthsCount - 1);
        $budgetsByMonth = Budget::with('category.children')
            ->where('user_id', $userId)
            ->whereRaw('year * 12 + month between ? and ?', [
                $firstMonth->year * 12 + $firstMonth->month,
                $endMonth->year * 12 + $endMonth->month,
            ])
            ->get()
            ->groupBy(fn (Budget $budget): string => sprintf('%04d-%02d', $budget->year, $budget->month));
        $transactionsByMonth = $transactions->groupBy(fn (Transaction $transaction): string => $transaction->date->format('Y-m'));

        $result = ['labels' => [], 'planned' => [], 'spent' => [], 'hasBudgets' => false];
        for ($offset = $monthsCount - 1; $offset >= 0; $offset--) {
            $month = $endMonth->subMonths($offset);
            $key = $month->format('Y-m');
            $budgets = $budgetsByMonth->get($key, collect())
                ->filter(fn (Budget $budget): bool => $budget->category->effectiveExpenseTreatment() === Category::TREATMENT_SPENDING);
            $progress = BudgetProgress::forPeriod($budgets, $transactionsByMonth->get($key, collect()), $month->month, $month->year);

            $result['labels'][] = $month->format('M Y');
            $result['planned'][] = (float) ($progress->sum(fn (array $row): int => Money::normalize($row['budget'])) / 100);
            // Use the full input for each month. A second cutoff here would exclude future entries from month-end reports.
            $result['spent'][] = (float) ($progress->sum(fn (array $row): int => Money::normalize($row['projected'])) / 100);
            $result['hasBudgets'] = $result['hasBudgets'] || $budgets->isNotEmpty();
        }

        return $result;
    }

    /** @param list<float> $values */
    private static function sumSeries(array $values): int
    {
        return array_sum(array_map(Money::normalize(...), $values));
    }

    public static function categoryName(?Transaction $transaction): string
    {
        $category = $transaction?->category;
        if ($category === null) {
            return 'Uncategorised';
        }

        return $category->parent ? $category->parent->name : $category->name;
    }
}
