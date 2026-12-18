<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Collection;

final class MonthlyFlow
{
    /**
     * The ledger shows every payment. Savings transfers must stay separate from spending.
     *
     * @param Collection<int, Transaction> $transactions
     * @return array{income: int, spending: int, invested: int, savings: int, transfers: int}
     */
    public static function ledgerTotals(Collection $transactions): array
    {
        $totals = self::totals($transactions);
        $totals['transfers'] = $transactions->sum(static fn (Transaction $entry): int => self::metric($entry) === null
            ? Money::normalize($entry->amount)
            : 0);

        return $totals;
    }

    /** Savings transfers do not contribute to cash flow a second time. */
    public static function metric(Transaction $transaction): ?string
    {
        if ($transaction->type === Transaction::TYPE_INCOME) {
            return 'income';
        }

        return match ($transaction->category?->effectiveExpenseTreatment() ?? Category::TREATMENT_SPENDING) {
            Category::TREATMENT_INVESTMENT => 'invested',
            Category::TREATMENT_SPENDING => 'spending',
            default => null,
        };
    }

    /**
     * @param Collection<int, Transaction> $transactions
     * @return array{income: int, spending: int, invested: int, savings: int}
     */
    public static function totals(Collection $transactions): array
    {
        $income = 0;
        $spending = 0;
        $invested = 0;

        foreach ($transactions as $transaction) {
            match (self::metric($transaction)) {
                'income' => $income += TransactionImpact::incomePennies($transaction),
                'spending' => $spending += TransactionImpact::expensePennies($transaction),
                'invested' => $invested += TransactionImpact::expensePennies($transaction),
                default => null,
            };
        }

        return [
            'income' => $income,
            'spending' => $spending,
            'invested' => $invested,
            'savings' => $income - $spending - $invested,
        ];
    }
}
