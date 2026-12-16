<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Collection;

class BudgetProgress
{
    /**
     * @param Collection<int, Budget> $budgets
     * @param Collection<int, Transaction> $transactions Projected occurrences for the selected month.
     * @return Collection<int, array{category: string, category_id: int, budget: string, actual: string, remaining: string, over: string, overspent: bool, percent: int|null, barPercent: int, status: string, isInvestment: bool, goalMet: bool, projected: string, projectedBalancePennies: int, projectedOverspent: bool}>
     */
    public static function forPeriod(Collection $budgets, Collection $transactions, int $month, int $year): Collection
    {
        $periodEnd = SelectedPeriod::clamp($month, $year)->startOfMonth()->endOfMonth();

        $today = today()->endOfDay();
        $expenses = $transactions->filter(fn (Transaction $transaction): bool => $transaction->type === Transaction::TYPE_EXPENSE
            && $transaction->date->lessThanOrEqualTo($periodEnd));

        return $budgets->map(function (Budget $budget) use ($expenses, $today): array {
            $limitPennies = Money::normalize($budget->amount);
            $isInvestment = $budget->category->effectiveExpenseTreatment() === Category::TREATMENT_INVESTMENT;
            $categoryIds = collect([$budget->category_id])
                ->merge($budget->category->children->pluck('id'))
                ->all();

            $spentPennies = 0;
            $projectedPennies = 0;
            foreach ($expenses as $expense) {
                if (!in_array($expense->category_id, $categoryIds, true)) {
                    continue;
                }

                $amount = TransactionImpact::expensePennies($expense);
                $projectedPennies += $amount;
                if ($expense->date->lessThanOrEqualTo($today)) {
                    $spentPennies += $amount;
                }
            }

            $percent = $limitPennies > 0
                ? (int) round($spentPennies * 100 / $limitPennies)
                : ($spentPennies === 0 ? 0 : null);
            $goalMet = $isInvestment && $spentPennies >= $limitPennies;
            $status = $isInvestment
                ? ($goalMet ? 'goal-met' : 'goal-short')
                : ($limitPennies === 0 && $spentPennies <= 0 ? 'safe'
                    : ($spentPennies > $limitPennies ? 'over'
                    : ($spentPennies >= $limitPennies ? 'limit'
                        : ($spentPennies * 5 >= $limitPennies * 4 ? 'near' : 'safe'))));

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
