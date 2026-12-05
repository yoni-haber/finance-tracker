<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PlannedPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class PaymentFunding
{
    /**
     * @param Collection<int, array{plan: PlannedPayment, due: CarbonImmutable, is_next: bool}> $payments
     * @return array{monthlyRecurring: int, monthlyGoals: int, dueByMonthEnd: int, dueInNextYear: int, goalContributions: array<int, int>}
     */
    public static function summarize(Collection $payments, CarbonImmutable $today): array
    {
        $monthStart = $today->startOfMonth();
        $nextMonth = $monthStart->addMonth();
        $nextYear = $today->addYear();
        $annualRecurring = 0;
        $dueByMonthEnd = 0;
        $dueInNextYear = 0;
        $goalContributions = [];

        foreach ($payments as ['plan' => $plan, 'due' => $due, 'is_next' => $isNext]) {
            $amount = Money::normalize($plan->amount);
            if ($due->lessThan($nextMonth)) {
                $dueByMonthEnd += $amount;
            }

            if ($due->greaterThanOrEqualTo($today) && $due->lessThan($nextYear)) {
                $dueInNextYear += $amount;
            }

            if (!$isNext) {
                continue;
            }

            if ($plan->frequency !== 'once') {
                $annualRecurring += $plan->frequency === 'quarterly' ? $amount * 4 : $amount;

                continue;
            }

            $contributionMonths = $monthStart->diffInMonths($due->startOfMonth());
            if ($contributionMonths > 0) {
                $goalContributions[$plan->id] = (int) ceil($amount / $contributionMonths);
            }
        }

        return [
            'monthlyRecurring' => (int) ceil($annualRecurring / 12),
            'monthlyGoals' => array_sum($goalContributions),
            'dueByMonthEnd' => $dueByMonthEnd,
            'dueInNextYear' => $dueInNextYear,
            'goalContributions' => $goalContributions,
        ];
    }
}
