<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\BankStatementImport;
use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Support\BankStatement\DuplicateDetector;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

readonly class StatementImportCommitter
{
    public function __construct(
        private BankStatementImport $bankStatementImport,
    ) {}

    /** @param Collection<int, ImportedTransaction> $rows */
    public static function reviewKey(Collection $rows): string
    {
        // An edit or restored duplicate in another tab requires fresh confirmation.
        $identities = [];
        foreach ($rows as $row) {
            $identities[$row->id] = [$row->hash, $row->category_id];
        }
        ksort($identities);

        return hash('sha256', serialize($identities));
    }

    /**
     * Commit imported transactions to create real Transaction records.
     *
     * @param array<int, array{token:string, skip:bool}> $decisions
     */
    public function commit(array $decisions = [], ?string $reviewedRows = null): bool
    {
        try {
            return DB::transaction(function () use ($decisions, $reviewedRows): bool {
                $import = BankStatementImport::forUser($this->bankStatementImport->user_id)
                    ->lockForUpdate()->findOrFail($this->bankStatementImport->id);
                if ($import->isCommitted()) {
                    return true;
                }

                $detector = new DuplicateDetector($import->user_id);
                if (!$import->isParsed() || $detector->restoreMissingMatches($import)) {
                    return false;
                }

                $importedTransactions = $import->importedTransactions()
                    ->committable()
                    ->lockForUpdate()
                    ->get();

                if ($reviewedRows !== null && $reviewedRows !== self::reviewKey($importedTransactions)) {
                    return false;
                }

                // Check again under the row lock. A charge may have appeared since review.
                $matches = $detector->ledgerMatches($importedTransactions);
                if (array_diff_key($decisions, $matches)) {
                    return false;
                }

                foreach ($matches as $id => $match) {
                    if (($decisions[$id]['token'] ?? null) !== $match['token']) {
                        return false;
                    }
                }

                $skipIds = array_keys(array_filter($decisions, static fn (array $decision): bool => $decision['skip']));
                if ($skipIds !== []) {
                    $import->importedTransactions()->whereKey($skipIds)->update(['is_duplicate' => true]);
                }

                $accepted = $importedTransactions->except($skipIds);
                $timestamp = now();
                foreach ($accepted->chunk(BankStatementConfig::TRANSACTION_CHUNK_SIZE) as $chunk) {
                    $payload = [];
                    foreach ($chunk as $row) {
                        $pennies = Money::normalize($row->amount);
                        $payload[] = [
                            'user_id' => $import->user_id,
                            'date' => $row->date->toDateString(),
                            'description' => $row->description,
                            'amount' => Money::fromPennies(abs($pennies)),
                            'type' => $pennies < 0 ? Transaction::TYPE_EXPENSE : Transaction::TYPE_INCOME,
                            'source_import_id' => $import->id,
                            'category_id' => $row->category_id,
                            'hash' => $row->original_hash ?? $row->hash,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ];
                    }

                    Transaction::insert($payload);
                    $import->importedTransactions()->whereKey($chunk->modelKeys())->update(['is_committed' => true]);
                }

                $import->update(['status' => BankStatementConfig::STATUS_COMMITTED]);
                DB::afterCommit($this->cleanupCsvFile(...));

                return true;
            });
        } catch (Exception $exception) {
            logger()->error('Failed to commit statement import', [
                'import_id' => $this->bankStatementImport->id,
                'error' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * Clean up CSV file after successful commit
     */
    private function cleanupCsvFile(): void
    {
        try {
            retry(3, function (): void {
                $disk = Storage::disk(BankStatementConfig::statementsDisk());
                $path = BankStatementConfig::statementPath($this->bankStatementImport->id);
                if ($disk->exists($path) && !$disk->delete($path)) {
                    throw new RuntimeException('Statement deletion failed.');
                }
            }, 100);
        } catch (Exception $error) {
            logger()->warning('Failed to delete CSV file after import', [
                'import_id' => $this->bankStatementImport->id,
                'error' => $error->getMessage(),
            ]);
        }
    }

    /**
     * Get summary statistics for the import
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        $transactions = $this->bankStatementImport->importedTransactions;

        return [
            'total' => $transactions->count(),
            'duplicates' => $transactions->where('is_duplicate', true)->count(),
            'new_transactions' => $transactions->where('is_duplicate', false)->count(),
            'total_amount' => Money::fromPennies($transactions->where('is_duplicate', false)->sum(static fn (ImportedTransaction $row): int => Money::normalize($row->amount))),
            'committed' => $transactions->where('is_committed', true)->count(),
        ];
    }
}
