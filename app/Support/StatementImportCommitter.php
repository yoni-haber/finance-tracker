<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\BankStatementImport;
use App\Models\Transaction;
use App\Support\BankStatement\DuplicateDetector;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

readonly class StatementImportCommitter
{
    public function __construct(
        private BankStatementImport $bankStatementImport,
    ) {}

    /**
     * Commit imported transactions to create real Transaction records.
     *
     * @param array<int, array{token:string, skip:bool}> $decisions
     */
    public function commit(array $decisions = []): bool
    {
        $this->bankStatementImport->refresh(); // Refresh to get latest status

        // Skip if already committed (idempotency)
        if ($this->bankStatementImport->isCommitted()) {
            return true;
        }

        if (!$this->bankStatementImport->isParsed()) {
            return false;
        }

        try {
            return DB::transaction(function () use ($decisions): bool {
                $importedTransactions = $this->bankStatementImport->importedTransactions()
                    ->committable()
                    ->lockForUpdate()  // Add row locking to prevent race conditions
                    ->get();

                // Check again under the row lock. A charge may have appeared since review.
                $matches = new DuplicateDetector($this->bankStatementImport->user_id)->ledgerMatches($importedTransactions);
                if (array_diff_key($decisions, $matches)) {
                    return false;
                }

                foreach ($matches as $id => $match) {
                    if (($decisions[$id]['token'] ?? null) !== $match['token']) {
                        return false;
                    }
                }

                foreach ($importedTransactions as $importedTransaction) {
                    if (isset($matches[$importedTransaction->id]) && $decisions[$importedTransaction->id]['skip']) {
                        $importedTransaction->update(['is_duplicate' => true]);

                        continue;
                    }

                    // For credit cards, parser has already flipped signs for business logic,
                    // but Transaction table should store positive amounts for expenses
                    $amount = (float) $importedTransaction->amount;

                    if ($this->bankStatementImport->isCreditCardStatement()) {
                        // Credit card: flip back to positive amounts, determine type from original CSV logic
                        $isExpense = $amount < 0; // Negative imported amount = expense
                        $amount = abs($amount); // Store positive amount
                        $type = $isExpense ? Transaction::TYPE_EXPENSE : Transaction::TYPE_INCOME;
                    } else {
                        // Bank statement: amounts are as-is
                        $type = $amount >= 0 ? Transaction::TYPE_INCOME : Transaction::TYPE_EXPENSE;
                        $amount = abs($amount); // Ensure positive amounts for consistency
                    }

                    // Create real transaction
                    Transaction::create([
                        'user_id' => $this->bankStatementImport->user_id,
                        'date' => $importedTransaction->date,
                        'description' => $importedTransaction->description,
                        'amount' => $amount,
                        'type' => $type,
                        'source_import_id' => $this->bankStatementImport->id,
                        'category_id' => $importedTransaction->category_id,
                        'is_recurring' => false,
                        'frequency' => null,
                        'recurring_until' => null,
                        // Use original_hash so re-uploading the same CSV detects the duplicate
                        // even if the user edited the description before committing.
                        'hash' => $importedTransaction->original_hash ?? $importedTransaction->hash,
                    ]);

                    // Mark imported transaction as committed
                    $importedTransaction->update(['is_committed' => true]);
                }

                // Update import status
                $this->bankStatementImport->update(['status' => BankStatementConfig::STATUS_COMMITTED]);

                // Clean up CSV file for GDPR compliance
                $this->cleanupCsvFile();

                return true;
            });
        } catch (Exception $exception) {
            logger()->error('Failed to commit statement import', [
                'import_id' => $this->bankStatementImport->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Clean up CSV file after successful commit
     */
    private function cleanupCsvFile(): void
    {
        $disk = Storage::disk(BankStatementConfig::statementsDisk());
        $filePath = BankStatementConfig::statementPath((int) $this->bankStatementImport->id);

        if ($disk->exists($filePath)) {
            try {
                $disk->delete($filePath);
                logger()->info('CSV file deleted for GDPR compliance', [
                    'import_id' => $this->bankStatementImport->id,
                    'user_id' => $this->bankStatementImport->user_id,
                ]);
            } catch (Exception $e) {
                // Log but don't fail the transaction - file clean-up is not critical
                logger()->warning('Failed to delete CSV file after import', [
                    'import_id' => $this->bankStatementImport->id,
                    'error' => $e->getMessage(),
                ]);
            }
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
            'total_amount' => $transactions->where('is_duplicate', false)->sum('amount'),
            'committed' => $transactions->where('is_committed', true)->count(),
        ];
    }
}
