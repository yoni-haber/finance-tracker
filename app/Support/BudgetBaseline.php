<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * @phpstan-type BaselineMonth array{label: string, income: int, spending: int, invested: int, surplus: int, remainder: int}
 * @phpstan-type BaselineCategory array{id: int|null, name: string, average: int, peak: int, peakMonth: string}
 * @phpstan-type Baseline array{completedMonths: int, months: list<BaselineMonth>, categories: list<BaselineCategory>, median: array{income: int, spending: int, surplus: int, remainder: int}, deficitMonths: int}
 */
final class BudgetBaseline
{
    /**
     * @param Collection<int, Transaction> $transactions
     * @return Baseline
     */
    public static function forPeriod(Collection $transactions, CarbonImmutable $firstMonth, CarbonImmutable $currentMonth): array
    {
        $transactionsByMonth = $transactions->groupBy(fn (Transaction $transaction): string => $transaction->date->format('Y-m'));
        $months = [];
        $categorySpending = [];
        $completedMonths = 0;

        for ($month = $firstMonth; $month->lessThan($currentMonth); $month = $month->addMonth()) {
            $completedMonths++;
            $entries = $transactionsByMonth->get($month->format('Y-m'), collect());
            $flow = MonthlyFlow::totals($entries);
            if ($flow['income'] === 0 && $flow['spending'] === 0 && $flow['invested'] === 0) {
                continue;
            }

            $label = $month->format('M Y');
            $months[] = [
                'label' => $label,
                'income' => $flow['income'],
                'spending' => $flow['spending'],
                'invested' => $flow['invested'],
                'surplus' => $flow['income'] - $flow['spending'],
                'remainder' => $flow['savings'],
            ];

            foreach ($entries as $entry) {
                $expense = TransactionImpact::expensePennies($entry);
                $category = $entry->category;
                if ($expense === 0 || ($category?->effectiveExpenseTreatment() ?? Category::TREATMENT_SPENDING) !== Category::TREATMENT_SPENDING) {
                    continue;
                }

                $group = $category->parent ?? $category;
                $key = $group->id ?? 'uncategorised';
                $categorySpending[$key] ??= ['id' => $group?->id, 'name' => $group->name ?? 'Uncategorised', 'amounts' => []];
                $categorySpending[$key]['amounts'][$label] = ($categorySpending[$key]['amounts'][$label] ?? 0) + $expense;
            }
        }

        $categories = [];
        $emptyMonths = array_fill_keys(array_column($months, 'label'), 0);

        foreach ($categorySpending as $category) {
            $amounts = array_replace($emptyMonths, $category['amounts']);
            arsort($amounts, SORT_NUMERIC);
            $peakMonth = array_key_first($amounts);
            assert($peakMonth !== null);
            $categories[] = [
                'id' => $category['id'],
                'name' => $category['name'],
                'average' => (int) round(array_sum($amounts) / count($months)),
                'peak' => $amounts[$peakMonth],
                'peakMonth' => $peakMonth,
            ];
        }

        usort($categories, fn (array $a, array $b): int => ($b['average'] <=> $a['average']) ?: strcmp($a['name'], $b['name']));

        return [
            'completedMonths' => $completedMonths,
            'months' => $months,
            'categories' => $categories,
            'median' => [
                'income' => self::median(array_column($months, 'income')),
                'spending' => self::median(array_column($months, 'spending')),
                'surplus' => self::median(array_column($months, 'surplus')),
                'remainder' => self::median(array_column($months, 'remainder')),
            ],
            'deficitMonths' => count(array_filter($months, fn (array $month): bool => $month['remainder'] < 0)),
        ];
    }

    /** @param list<int> $amounts */
    private static function median(array $amounts): int
    {
        if ($amounts === []) {
            return 0;
        }

        sort($amounts, SORT_NUMERIC);
        $middle = intdiv(count($amounts), 2);

        return count($amounts) % 2 === 0
            ? (int) round(($amounts[$middle - 1] + $amounts[$middle]) / 2)
            : $amounts[$middle];
    }
}
