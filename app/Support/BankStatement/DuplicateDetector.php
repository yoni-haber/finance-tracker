<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Support\BankStatementConfig;
use App\Support\Money;
use App\Support\TransactionReport;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

readonly class DuplicateDetector
{
    public function __construct(
        private int $userId,
    ) {}

    /**
     * Detect and mark duplicates in transaction collection
     *
     * @param list<array{date: Carbon|string, description: string, amount: float, external_id?: string|null}> $transactions
     * @return list<array{date: Carbon|string, description: string, amount: float, external_id?: string|null, hash: string, is_duplicate: bool}>
     */
    public function detectDuplicates(array $transactions): array
    {
        return array_values(collect($transactions)->map(function (array $transaction): array {
            $hash = $this->generateTransactionHash(
                $this->userId,
                $transaction['date'],
                $transaction['amount'],
                $transaction['description'],
            );

            $transaction['hash'] = $hash;
            $transaction['is_duplicate'] = $this->isDuplicate($hash);

            return $transaction;
        })->values()->all());
    }

    /**
     * Generate unique hash for transaction
     */
    public function generateTransactionHash(int $userId, Carbon|string $date, float $amount, string $description): string
    {
        $dateString = is_string($date) ? $date : $date->toDateString();
        $amountString = number_format($amount, BankStatementConfig::AMOUNT_DECIMAL_PLACES, '.', '');

        $hashString = $userId . '|' . $dateString . '|' . $amountString . '|' . $description;

        return hash(BankStatementConfig::HASH_ALGORITHM, $hashString);
    }

    /**
     * Check if transaction hash already exists
     */
    private function isDuplicate(string $hash): bool
    {
        return $this->isDuplicateExcluding($hash);
    }

    public function isDuplicateExcluding(string $hash, ?int $excludeImportedTransactionId = null): bool
    {
        if (Transaction::forUser($this->userId)->where('hash', $hash)->exists()) {
            return true;
        }

        // Siblings in this file remain possible matches, including after inline edits.
        $importId = $excludeImportedTransactionId === null ? null
            : ImportedTransaction::whereKey($excludeImportedTransactionId)->value('import_id');

        return ImportedTransaction::whereHas('bankStatementImport', fn ($query) => $query->where('user_id', $this->userId))
            ->when($importId, fn ($query) => $query->where('import_id', '!=', $importId))
            ->where(fn ($query) => $query->where('hash', $hash)->orWhere('original_hash', $hash))
            ->exists();
    }

    /**
     * Match the same dated charges the ledger displays, including schedule exceptions.
     * These need a human decision because two identical purchases can be genuine.
     *
     * @param Collection<int, ImportedTransaction> $rows
     * @return array<int, array{token:string, recurring:bool}>
     */
    public function ledgerMatches(Collection $rows): array
    {
        $pending = $rows->where('is_duplicate', false);
        if ($pending->isEmpty()) {
            return [];
        }

        $ledger = TransactionReport::projectedForRange($this->userId, $pending->min('date'), $pending->max('date'));
        $index = [];
        foreach ($ledger as $entry) {
            $amount = Money::normalize($entry->amount);
            if ($entry->type === Transaction::TYPE_EXPENSE) {
                $amount = -$amount;
            }
            $key = $this->matchKey($entry->date, $amount, (string) $entry->description);
            $index[$key] = ['token' => $entry->id . '-' . $key, 'recurring' => $entry->is_recurring];
        }

        $matches = [];
        foreach ($pending as $row) {
            $key = $this->matchKey($row->date, Money::normalize($row->amount), $row->description);
            if (isset($index[$key])) {
                $matches[$row->id] = $index[$key];
            }
        }

        return $matches;
    }

    private function matchKey(Carbon $date, int $pennies, string $description): string
    {
        return hash('sha256', $date->toDateString() . '|' . $pennies . '|' . Str::squish(Str::upper($description)));
    }
}
