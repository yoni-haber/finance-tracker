<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PlannedPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection as SupportCollection;
use LengthException;

final class PlannedPayments
{
    /** @return SupportCollection<int, PlannedPayment> */
    public static function outstanding(int $userId, ?int $limit = null): SupportCollection
    {
        $query = PlannedPayment::query()->where('user_id', $userId);
        if ($limit !== null) {
            $query->where(fn ($q) => $q->where('frequency', '!=', 'once')->orWhere('completed_occurrences', 0))
                ->limit($limit + 1);
        }
        $plans = $query->get();
        if ($limit !== null && $plans->count() > $limit) {
            throw new LengthException();
        }

        return $plans
            ->filter(fn (PlannedPayment $plannedPayment): bool => $plannedPayment->nextDueDate() instanceof CarbonImmutable)
            ->sort(fn (PlannedPayment $a, PlannedPayment $b): int => ($a->nextDueDate() <=> $b->nextDueDate()) ?: ($a->id <=> $b->id))
            ->values();
    }

    /** @return SupportCollection<int, array{plan: PlannedPayment, due: CarbonImmutable, is_next: bool}> */
    public static function nextTwelveMonths(int $userId, ?CarbonImmutable $asOf = null, ?int $limit = null): SupportCollection
    {
        $today = $asOf ?? CarbonImmutable::parse(today()->toDateString());
        $end = $today->addYear();
        $occurrences = collect();

        foreach (self::outstanding($userId, $limit) as $plan) {
            $nextIndex = $plan->completed_occurrences;
            $index = $nextIndex;
            $due = $plan->dueDateForOccurrence($index);

            if ($due->isBefore($today)) {
                $occurrences->push(['plan' => $plan, 'due' => $due, 'is_next' => true]);
            }

            if ($plan->frequency === 'once') {
                if ($due->greaterThanOrEqualTo($today)) {
                    $occurrences->push(['plan' => $plan, 'due' => $due, 'is_next' => true]);
                }

                continue;
            }

            while ($due->isBefore($today)) {
                $index++;
                $due = $plan->dueDateForOccurrence($index);
            }

            if ($index === $nextIndex && $due->isAfter($end)) {
                $occurrences->push(['plan' => $plan, 'due' => $due, 'is_next' => true]);
            }

            while ($due->lessThanOrEqualTo($end)) {
                $occurrences->push(['plan' => $plan, 'due' => $due, 'is_next' => $index === $nextIndex]);
                $index++;
                $due = $plan->dueDateForOccurrence($index);
            }
        }

        return $occurrences
            ->sort(fn (array $a, array $b): int => ($a['due'] <=> $b['due']) ?: ($a['plan']->id <=> $b['plan']->id))
            ->values();
    }
}
