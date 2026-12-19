<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

use App\Models\BankStatementImport;
use App\Support\BankStatementConfig;
use Carbon\Carbon;
use Exception;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

readonly class BankStatementImportProcessor
{
    public function __construct(
        private BankStatementImport $bankStatementImport,
    ) {}

    /**
     * Process the bank statement import
     *
     * @throws Throwable
     */
    public function process(): bool
    {
        if ($this->bankStatementImport->isParsed() || $this->bankStatementImport->isCommitted()) {
            return true;
        }

        $token = (string) Str::uuid();
        $claimed = BankStatementImport::whereKey($this->bankStatementImport->id)
            ->where(function ($query): void {
                $query->whereIn('status', [BankStatementConfig::STATUS_UPLOADED, BankStatementConfig::STATUS_FAILED])
                    ->orWhere(fn ($query) => $query->where('status', BankStatementConfig::STATUS_PARSING)
                        ->where('updated_at', '<=', now()->subSeconds(BankStatementConfig::JOB_TIMEOUT_SECONDS)));
            })->update(['status' => BankStatementConfig::STATUS_PARSING, 'parse_token' => $token]);

        if (!$claimed) {
            $this->bankStatementImport->refresh();

            return $this->bankStatementImport->isParsed() || $this->bankStatementImport->isCommitted();
        }

        try {
            $this->bankStatementImport->refresh();

            return $this->parse($token);
        } catch (Throwable $error) {
            // Retry immediately on a transient failure. A dead worker's lease expires independently.
            $this->release($token, BankStatementConfig::STATUS_UPLOADED);

            throw $error;
        }
    }

    private function release(string $token, string $status): void
    {
        BankStatementImport::whereKey($this->bankStatementImport->id)->where('parse_token', $token)
            ->update(['status' => $status, 'parse_token' => null]);
    }

    private function parse(string $token): bool
    {
        $filePath = BankStatementConfig::statementPath($this->bankStatementImport->id);
        $disk = Storage::disk(BankStatementConfig::statementsDisk());

        if (!$this->bankStatementImport->bankProfile) {
            logger()->error('Bank statement parsing failed', [
                'import_id' => $this->bankStatementImport->id,
                'error' => 'Bank profile is required for parsing',
            ]);
            $this->release($token, BankStatementConfig::STATUS_FAILED);

            return false;
        }

        if (!$disk->exists($filePath)) {
            logger()->error('Bank statement parsing failed', [
                'import_id' => $this->bankStatementImport->id,
                'error' => 'CSV file not found - ' . $filePath,
            ]);
            $this->release($token, BankStatementConfig::STATUS_FAILED);

            return false;
        }

        // The web request and queue worker do not share a filesystem in production,
        // so the CSV lives on a shared disk (e.g. S3). Copy it to a local temp file
        // for SplFileObject, which needs a real path, then always clean it up.
        $localPath = $this->copyToLocalTempFile($disk, $filePath);

        // Step 1: Read CSV file
        $csvFileReader = new CsvFileReader($localPath, $this->bankStatementImport->bankProfile);
        try {
            $rows = $csvFileReader->readRows(numbered: true);
        } catch (Exception $exception) {
            logger()->error('Bank statement parsing failed', [
                'import_id' => $this->bankStatementImport->id,
                'error' => 'CSV file not found - ' . $exception->getMessage(),
            ]);
            $this->release($token, BankStatementConfig::STATUS_FAILED);

            return false;
        } finally {
            if (is_file($localPath)) {
                @unlink($localPath);
            }
        }

        // Step 2: Parse rows into transactions
        $transactionRowParser = new TransactionRowParser($this->bankStatementImport->bankProfile);
        $rejected = [];
        $transactions = $this->parseRows($rows->all(), $transactionRowParser, $rejected);
        $detector = new DuplicateDetector($this->bankStatementImport->user_id);
        $staged = $detector->detectDuplicates(array_values($transactions->all()), $this->bankStatementImport->id);

        return $this->saveImportedTransactions(collect($staged), $token, $rejected);
    }

    /**
     * Copy the statement CSV from the (possibly remote) statements disk to a
     * local temporary file so it can be read with SplFileObject.
     */
    private function copyToLocalTempFile(Filesystem $filesystem, string $path): string
    {
        $stream = $filesystem->readStream($path);

        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to read statement file from disk: ' . $path);
        }

        try {
            $tempPath = tempnam(sys_get_temp_dir(), 'statement_');

            if ($tempPath === false) {
                throw new RuntimeException('Unable to create a temporary file for statement parsing.');
            }

            try {
                if (file_put_contents($tempPath, $stream) === false) {
                    throw new RuntimeException('Unable to copy the statement to a temporary file.');
                }
            } catch (Throwable $error) {
                @unlink($tempPath);

                throw $error;
            }
        } finally {
            fclose($stream);
        }

        return $tempPath;
    }

    /**
     * Parse CSV rows into transaction data
     *
     * @param array<int, array<int, string|null>> $rows
     * @param array<int, string> $rejected
     * @return Collection<int, array{date: Carbon, description: string, amount: string, external_id: null}>
     */
    private function parseRows(array $rows, TransactionRowParser $transactionRowParser, array &$rejected = []): Collection
    {
        /** @var Collection<int, array{date: Carbon, description: string, amount: string, external_id: null}> $transactions */
        $transactions = collect();
        foreach ($rows as $number => $row) {
            try {
                $parsed = $transactionRowParser->parseRow($row, $reason);
            } catch (Exception) {
                $parsed = null;
                $reason = 'Unreadable row';
            }

            if ($parsed === null) {
                $rejected[$number] = $reason ?? 'Unreadable row';
                logger()->warning('Failed to parse CSV row', [
                    'import_id' => $this->bankStatementImport->id,
                    'row_number' => $number,
                    'reason' => $reason,
                ]);
            } else {
                $transactions->push($parsed);
            }
        }

        return $transactions;
    }

    /**
     * Save imported transactions to database and mark the import as parsed,
     * all within a single transaction so the two operations are atomic.
     * Any existing rows are deleted first so re-processing after STATUS_FAILED
     * cannot produce duplicate staged transactions.
     *
     * @param Collection<int, array{date: Carbon|string, description: string, amount: float|string, external_id?: string|null, hash: string, is_duplicate: bool, provisional_duplicate: bool}> $transactions
     * @param array<int, string> $rejected
     *
     * @throws Throwable
     */
    private function saveImportedTransactions(Collection $transactions, string $token, array $rejected): bool
    {
        return DB::transaction(function () use ($transactions, $token, $rejected): bool {
            $owner = BankStatementImport::whereKey($this->bankStatementImport->id)
                ->where('parse_token', $token)->lockForUpdate()->first();
            if (!$owner) {
                return false;
            }

            // Clear any rows from a previous failed attempt before re-inserting.
            $this->bankStatementImport->importedTransactions()->delete();

            $transactions->chunk(BankStatementConfig::TRANSACTION_CHUNK_SIZE)
                ->each(function ($chunk): void {
                    $data = $chunk->map(fn ($transaction): array => [
                        'import_id' => $this->bankStatementImport->id,
                        'date' => $transaction['date'],
                        'description' => $transaction['description'],
                        'amount' => $transaction['amount'],
                        'hash' => $transaction['hash'],
                        'original_hash' => $transaction['hash'],
                        'is_duplicate' => $transaction['is_duplicate'],
                        'provisional_duplicate' => $transaction['provisional_duplicate'],
                        'external_id' => $transaction['external_id'] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ])->toArray();

                    $this->bankStatementImport->importedTransactions()->insert($data);
                });

            $owner->forceFill(['status' => BankStatementConfig::STATUS_PARSED, 'parse_token' => null, 'rejected_rows' => $rejected])->save();

            return true;
        });
    }
}
