<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class BudgetProgress
{
    /**
     * @param Collection<int, Budget> $budgets
     * @param Collection<int, Transaction> $transactions Projected occurrences for the selected month.
     * @return Collection<int, array{category: string, category_id: int, budget: string, actual: string, remaining: string, over: string, overspent: bool, percent: int|null, barPercent: int, status: string, isInvestment: bool, goalMet: bool, projected: string, projectedBalancePennies: int, projectedOverspent: bool}>
     */
    public static function forPeriod(Collection $budgets, Collection $transactions, int $month, int $year, ?CarbonImmutable $actualThrough = null): Collection
    {
        $periodEnd = SelectedPeriod::clamp($month, $year)->startOfMonth()->endOfMonth();

        $today = ($actualThrough ?? today())->endOfDay();
        $actual = [];
        $projected = [];
        foreach ($transactions as $expense) {
            if ($expense->type !== Transaction::TYPE_EXPENSE || $expense->date->greaterThan($periodEnd)) {
                continue;
            }
            $categoryId = ReportInsights::categoryId($expense);
            $amount = TransactionImpact::expensePennies($expense);
            $projected[$categoryId] = ($projected[$categoryId] ?? 0) + $amount;
            if ($expense->date->lessThanOrEqualTo($today)) {
                $actual[$categoryId] = ($actual[$categoryId] ?? 0) + $amount;
            }
        }

        return $budgets->map(function (Budget $budget) use ($actual, $projected): array {
            $limitPennies = Money::normalize($budget->amount);
            $isInvestment = $budget->category->effectiveExpenseTreatment() === Category::TREATMENT_INVESTMENT;
            $spentPennies = $actual[$budget->category_id] ?? 0;
            $projectedPennies = $projected[$budget->category_id] ?? 0;

            $percent = $limitPennies > 0
                ? (int) round($spentPennies * 100 / $limitPennies)
                : ($spentPennies === 0 ? 0 : null);
            $goalMet = $isInvestment && $spentPennies >= $limitPennies;
            $status = $isInvestment
                ? ($goalMet ? 'goal-met' : 'goal-short')
                : self::spendingStatus($spentPennies, $limitPennies);

            return [
                'category' => $budget->category->name,
                'category_id' => $budget->category_id,
                'budget' => Money::fromPennies($limitPennies),
                'actual' => Money::fromPennies($spentPennies),
                'remaining' => Money::fromPennies(max(0, $limitPennies - $spentPennies)),
                'over' => Money::fromPennies($isInvestment ? 0 : max(0, $spentPennies - $limitPennies)),
                'overspent' => !$isInvestment && $spentPennies > $limitPennies,
                'percent' => $percent,
                'barPercent' => $percent === null ? 100 : min(100, max(0, $percent)),
                'status' => $status,
                'isInvestment' => $isInvestment,
                'goalMet' => $goalMet,
                'projected' => Money::fromPennies($projectedPennies),
                'projectedBalancePennies' => $limitPennies - $projectedPennies,
                'projectedOverspent' => !$isInvestment && $projectedPennies > $limitPennies,
            ];
        });
    }

    private static function spendingStatus(int $spent, int $limit): string
    {
        return match (true) {
            $limit === 0 && $spent <= 0 => 'safe',
            $spent > $limit => 'over',
            $spent === $limit => 'limit',
            $spent * 5 >= $limit * 4 => 'near',
            default => 'safe',
        };
    }

    /**
     * Show actual overruns first, then forecast overruns, then current usage.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function compare(array $a, array $b): int
    {
        return ($a['isInvestment'] <=> $b['isInvestment'])
            ?: ($b['overspent'] <=> $a['overspent'])
            ?: ($b['projectedOverspent'] <=> $a['projectedOverspent'])
            ?: (($b['percent'] === null) <=> ($a['percent'] === null))
            ?: ($b['percent'] <=> $a['percent'])
            ?: strcmp($a['category'], $b['category']);
    }
}
