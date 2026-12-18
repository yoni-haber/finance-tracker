<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TransactionEditor
{
    /** @param array<string, mixed> $data */
    public static function save(?int $id, ?string $date, string $scope, array $data): ?Transaction
    {
        if ($id === null) {
            return Transaction::create($data);
        }

        return DB::transaction(function () use ($id, $date, $scope, $data): ?Transaction {
            $series = Transaction::forUser($data['user_id'])->lockForUpdate()->find($id);
            if (!$series) {
                return null;
            }

            if ($date !== null) {
                $day = CarbonImmutable::parse($date);
                if (!$series->is_recurring || $series->projectOccurrencesForRange($day, $day)->isEmpty()) {
                    return null;
                }

                if ($scope === 'only') {
                    // The replacement is an ordinary editable entry. Suppress just the original date.
                    $series->occurrenceExceptions()->create(['date' => $date]);

                    return Transaction::create(array_replace($data, [
                        'is_recurring' => false, 'frequency' => null, 'recurring_until' => null,
                    ]));
                }

                if ($scope === 'future' && $day->greaterThan($series->date)) {
                    $series->update(['recurring_until' => $day->subDay()->toDateString()]);
                    $anchorDay = $series->recurrence_day ?? $series->date->day;
                    if ($data['date'] === $date && $series->frequency === $data['frequency'] && $anchorDay !== $day->day) {
                        $data['recurrence_day'] = $anchorDay;
                    }

                    $future = Transaction::create($data);
                    $series->occurrenceExceptions()->whereDate('date', '>=', $date)
                        ->update(['transaction_id' => $future->id]);

                    return $future;
                }
            }

            if ($series->recurrence_day && ($data['date'] !== $series->date->toDateString() || $series->frequency !== $data['frequency'])) {
                $data['recurrence_day'] = null;
            }
            $series->update($data);

            return $series;
        });
    }
}
