<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

use App\Models\BankStatementImport;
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
     * @param list<array{date: Carbon|string, description: string, amount: float|string, external_id?: string|null}> $transactions
     * @return list<array{date: Carbon|string, description: string, amount: float|string, external_id?: string|null, hash: string, is_duplicate: bool, provisional_duplicate: bool}>
     */
    public function detectDuplicates(array $transactions, ?int $importId = null): array
    {
        $hashes = array_map(fn (array $row): string => $this->generateTransactionHash(
            $this->userId, $row['date'], $row['amount'], $row['description'],
        ), $transactions);

        $known = $this->knownHashes($hashes, $importId);
        $result = [];
        foreach ($transactions as $index => $transaction) {
            $hash = $hashes[$index];
            $isDuplicate = $known[$hash] ?? false;
            $result[] = $transaction + [
                'hash' => $hash,
                'is_duplicate' => $isDuplicate,
                'provisional_duplicate' => $isDuplicate,
            ];
        }

        return $result;
    }

    public function generateTransactionHash(int $userId, Carbon|string $date, float|string $amount, string $description): string
    {
        $day = is_string($date) ? $date : $date->toDateString();
        $decimal = Money::fromPennies(Money::normalize($amount));

        return hash(BankStatementConfig::HASH_ALGORITHM, implode('|', [$userId, $day, $decimal, $description]));
    }

    /** @param array<int, string> $hashes
     * @return array<string, true>
     */
    private function knownHashes(array $hashes, ?int $importId): array
    {
        $known = [];
        foreach (array_chunk(array_unique($hashes), BankStatementConfig::TRANSACTION_CHUNK_SIZE) as $chunk) {
            $ledger = Transaction::forUser($this->userId)->whereIn('hash', $chunk)->pluck('hash');
            foreach ($ledger as $hash) {
                $known[$hash] = true;
            }

            // A skipped row is not independent evidence of a purchase.
            $staged = ImportedTransaction::notDuplicate()
                ->whereHas('bankStatementImport', fn ($query) => $query->where('user_id', $this->userId)
                    ->where('status', '!=', BankStatementConfig::STATUS_FAILED))
                ->when($importId, fn ($query) => $query->where('import_id', '!=', $importId))
                ->where(fn ($query) => $query->whereIn('hash', $chunk)->orWhereIn('original_hash', $chunk))
                ->get(['hash', 'original_hash']);
            foreach ($staged as $row) {
                $known[$row->hash] = true;
                if ($row->original_hash !== null) {
                    $known[$row->original_hash] = true;
                }
            }
        }

        return $known;
    }

    public function isDuplicateExcluding(string $hash, ?int $excludeImportedTransactionId = null): bool
    {
        $importId = $excludeImportedTransactionId === null ? null
            : ImportedTransaction::whereKey($excludeImportedTransactionId)
                ->whereHas('bankStatementImport', fn ($query) => $query->where('user_id', $this->userId))
                ->value('import_id');

        return isset($this->knownHashes([$hash], $importId)[$hash]);
    }

    /** Restore automatic skips whose source disappeared. Require fresh confirmation after a change. */
    public function restoreMissingMatches(BankStatementImport $import): bool
    {
        $skipped = $import->importedTransactions()->where('provisional_duplicate', true)->pluck('hash', 'id');
        $known = $this->knownHashes($skipped->all(), $import->id);
        $missing = $skipped->reject(static fn (string $hash): bool => isset($known[$hash]));

        if ($missing->isEmpty()) {
            return false;
        }

        // Even if another review restored the rows first, the current decision is stale.
        $import->importedTransactions()->whereKey($missing->keys())->where('provisional_duplicate', true)
            ->update(['is_duplicate' => false, 'provisional_duplicate' => false]);

        return true;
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
