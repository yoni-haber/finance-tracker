<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

final class TransactionSearch
{
    private const int PAGE_SIZE = 20;

    /**
     * @param array<int, int>|int|null $effectiveCategoryFilter
     * @return LengthAwarePaginator<int, Transaction>
     */
    public static function paginate(
        int $userId, string $search, ?CarbonImmutable $start,
        int|array|null $effectiveCategoryFilter, ?int $importId, ?string $type, int $page,
    ): LengthAwarePaginator {
        $searching = $search !== '';
        $pattern = '%' . $search . '%';
        $amount = self::searchAmount($search);
        $direction = match (true) {
            str_starts_with($search, '+') => Transaction::TYPE_INCOME,
            str_starts_with($search, '-'), str_starts_with($search, '−') => Transaction::TYPE_EXPENSE,
            default => null,
        };
        $through = $start?->endOfMonth() ?? today()->endOfDay();

        $query = Transaction::forUser($userId)
            ->forCategory($effectiveCategoryFilter)
            ->with('category.parent')
            ->when($importId, fn (Builder $builder) => $builder->where('source_import_id', $importId))
            ->when($type, fn (Builder $builder): Builder => $builder->where('type', $type))
            ->when($searching, function (Builder $query) use ($pattern, $amount, $through, $start, $direction): void {
                $query->where('date', '<=', $through->toDateString())->with('occurrenceExceptions');
                if ($start instanceof CarbonImmutable) {
                    $query->where(fn (Builder $candidate) => $candidate->where('is_recurring', true)
                        ->orWhere('date', '>=', $start->toDateString()));
                }
                if ($direction && $amount !== null) {
                    $query->where('type', $direction)->where('amount', $amount);
                } else {
                    $query->where(function (Builder $builder) use ($pattern, $amount): void {
                        $builder->where('description', 'like', $pattern)
                            ->orWhereHas('category', function (Builder $builder) use ($pattern): void {
                                $builder->where('name', 'like', $pattern)
                                    ->orWhereHas('parent', fn (Builder $builder) => $builder->where('name', 'like', $pattern));
                            });

                        if ($amount !== null) {
                            $builder->orWhere('amount', $amount);
                        }
                    });
                }
            });

        if (!$searching) {
            return $query->orderByDesc('date')->orderByDesc('id')->paginate(self::PAGE_SIZE, page: $page);
        }

        // Sort scalar keys once. Only visible occurrences need Eloquent replicas.
        $keys = [];
        foreach ($query->get() as $transaction) {
            $id = $transaction->id;
            foreach ($transaction->occurrenceDatesForRange($start ?? $transaction->date, $through) as $date) {
                $keys[] = [$date->toDateString(), $id, $transaction];
            }
        }

        usort($keys, static fn (array $a, array $b): int => ($b[0] <=> $a[0]) ?: ($b[1] <=> $a[1]));
        $rows = [];
        foreach (array_slice($keys, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE) as [$day, , $transaction]) {
            $rows[] = $transaction->replicateForDate(Carbon::parse($day));
        }

        return new LengthAwarePaginator($rows, count($keys), self::PAGE_SIZE, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    private static function searchAmount(string $search): ?string
    {
        if (!preg_match('/^[+−-]?\s*£?\s*(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?$/u', $search)) {
            return null;
        }

        $normalized = preg_replace('/[,+−£\s-]/u', '', $search);
        if (!$normalized || strlen(explode('.', $normalized)[0]) > 10) {
            return null;
        }

        return Money::fromPennies(Money::normalize($normalized));
    }
}
