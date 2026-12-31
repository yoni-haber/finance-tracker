<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\BankProfile;
use App\Models\BankStatementImport;
use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BankStatement\BankStatementImportProcessor;
use App\Support\BankStatement\DuplicateDetector;
use App\Support\BankStatement\TransactionRowParser;
use App\Support\BankStatementConfig;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class BankStatementImportProcessorTest extends TestCase
{
    use RefreshDatabase;

    public function test_claiming_a_statement_reloads_the_current_profile_before_parsing(): void
    {
        $import = BankStatementImport::factory()->create();
        $import->load('bankProfile');
        $profile = $import->bankProfile()->firstOrFail();
        $profile->update(['config' => [
            'columns' => ['date' => 2, 'description' => 0, 'amount' => 1],
            'date_format' => 'Y-m-d', 'has_header' => true,
        ]]);
        Storage::fake('local')->put(BankStatementConfig::statementPath($import->id), "Shop,Value,Day\nLunch,12.35,2026-02-28");

        $this->assertTrue(new BankStatementImportProcessor($import)->process());
        $this->assertSame('LUNCH', $import->importedTransactions()->sole()->description);
    }

    public function test_parses_single_amount_column_csv(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        // Create test CSV content with header
        $csvContent = "Date,Description,Amount\n01/01/2026,Test Transaction,100.50\n02/01/2026,Another Transaction,-50.25";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_PARSED, $fresh->status);

        $transactions = $import->importedTransactions;
        $this->assertCount(2, $transactions);

        $firstTransaction = $transactions->first();
        $this->assertInstanceOf(ImportedTransaction::class, $firstTransaction);
        $this->assertEquals('2026-01-01', $firstTransaction->date->toDateString());
        $this->assertEquals('TEST TRANSACTION', $firstTransaction->description);
        $this->assertEqualsWithDelta(100.50, $firstTransaction->amount, PHP_FLOAT_EPSILON);
        $this->assertFalse($firstTransaction->is_duplicate);
    }

    public function test_reads_csv_from_configured_non_local_statements_disk(): void
    {
        // Simulate production: statements live on a shared (non-local) disk that
        // the worker reads from. The local disk is deliberately NOT faked, so any
        // hard-coded reliance on the local disk would fail to find the file.
        config(['filesystems.statements_disk' => 's3']);
        Storage::fake('s3');

        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Amount\n01/01/2026,Remote Transaction,100.50";
        Storage::disk('s3')->put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_PARSED, $fresh->status);

        $transaction = $import->importedTransactions->first();
        $this->assertInstanceOf(ImportedTransaction::class, $transaction);
        $this->assertEquals('REMOTE TRANSACTION', $transaction->description);
        $this->assertEqualsWithDelta(100.50, $transaction->amount, PHP_FLOAT_EPSILON);
    }

    public function test_parses_debit_credit_columns_csv(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'debit' => 2, 'credit' => 3],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Debit,Credit\n01/01/2026,Income Transaction,,100.50\n02/01/2026,Expense Transaction,50.25,";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);

        $transactions = $import->importedTransactions;
        $this->assertCount(2, $transactions);

        $incomeTransaction = $transactions->where('amount', '>', 0)->first();
        $expenseTransaction = $transactions->where('amount', '<', 0)->first();

        $this->assertInstanceOf(ImportedTransaction::class, $incomeTransaction);
        $this->assertInstanceOf(ImportedTransaction::class, $expenseTransaction);
        $this->assertEqualsWithDelta(100.50, $incomeTransaction->amount, PHP_FLOAT_EPSILON);
        $this->assertEquals(-50.25, $expenseTransaction->amount);
    }

    public function test_applies_credit_card_amount_transformation(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'credit_card',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Amount\n01/01/2026,Purchase,100.50\n02/01/2026,Payment,-200.00";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);

        $transactions = $import->importedTransactions;
        $this->assertCount(2, $transactions);

        $purchase = $transactions->where('description', 'PURCHASE')->first();
        $payment = $transactions->where('description', 'PAYMENT')->first();

        $this->assertInstanceOf(ImportedTransaction::class, $purchase);
        $this->assertInstanceOf(ImportedTransaction::class, $payment);
        // Credit card: positive CSV amount = purchase = expense (negative)
        $this->assertEquals(-100.50, $purchase->amount);
        // Credit card: negative CSV amount = payment = income (positive)
        $this->assertEqualsWithDelta(200.00, $payment->amount, PHP_FLOAT_EPSILON);
    }

    public function test_detects_duplicates_against_existing_transactions(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        // Create existing transaction with hash
        $existingTransaction = Transaction::factory()->for($user)->create([
            'date' => '2026-01-01',
            'description' => 'EXISTING TRANSACTION',
            'amount' => 100.50,
        ]);

        // Generate hash for the existing transaction
        $duplicateDetector = new DuplicateDetector($user->id);
        $description = $existingTransaction->description;
        $this->assertNotNull($description);
        $hash = $duplicateDetector->generateTransactionHash($user->id, $existingTransaction->date, (float) $existingTransaction->amount, $description);
        $existingTransaction->update(['hash' => $hash]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Amount\n01/01/2026,Existing Transaction,100.50\n02/01/2026,New Transaction,75.00";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);

        $transactions = $import->importedTransactions;
        $this->assertCount(2, $transactions);

        $duplicate = $transactions->where('description', 'EXISTING TRANSACTION')->first();
        $newTransaction = $transactions->where('description', 'NEW TRANSACTION')->first();

        $this->assertInstanceOf(ImportedTransaction::class, $duplicate);
        $this->assertInstanceOf(ImportedTransaction::class, $newTransaction);
        $this->assertTrue($duplicate->is_duplicate);
        $this->assertFalse($newTransaction->is_duplicate);
    }

    public function test_handles_different_date_formats(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'Y-m-d',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Amount\n2026-01-04,Test Transaction,100.00";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);

        $transaction = $import->importedTransactions->first();
        $this->assertInstanceOf(ImportedTransaction::class, $transaction);
        $this->assertEquals('2026-01-04', $transaction->date->toDateString());
    }

    public function test_fails_gracefully_with_invalid_csv(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => false,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        Storage::fake('local');
        // Create a CSV file that will cause a fundamental parsing error
        Storage::put(sprintf('statements/%d.csv', $import->id), 'This is not a valid CSV file at all - it will cause parsing issues');

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        // Even invalid CSV shouldn't crash - it should return true but create no transactions
        $this->assertTrue($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_PARSED, $fresh->status);

        // Should not create any transactions
        $this->assertCount(0, $import->importedTransactions);
    }

    public function test_fails_when_file_missing(): void
    {
        $log = Log::spy();

        $user = User::factory()->create();
        $profile = BankProfile::factory()->create();
        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        Storage::fake('local'); // File doesn't exist

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertFalse($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_FAILED, $fresh->status);

        // Assert that the error was logged with the exact "not found - <path>" message,
        // so reordering or dropping the path operand is caught.
        $log->shouldHaveReceived('error')
            ->once()
            ->with('Bank statement parsing failed', Mockery::on(fn ($context): bool => $context['import_id'] === $import->id
                && $context['error'] === sprintf('CSV file not found - statements/%d.csv', $import->id)));
    }

    public function test_unreadable_statement_stream_raises_an_error_without_leaving_a_temporary_file(): void
    {
        $import = BankStatementImport::factory()->create();
        $path = sprintf('statements/%d.csv', $import->id);
        $disk = $this->createMock(Filesystem::class);
        $disk->expects($this->once())->method('exists')->with($path)->willReturn(true);
        $disk->expects($this->once())->method('readStream')->with($path)->willReturn(null);
        Storage::shouldReceive('disk')->with(BankStatementConfig::statementsDisk())->andReturn($disk);
        $pattern = sys_get_temp_dir() . '/statement_*';
        $before = glob($pattern) ?: [];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to read statement file from disk: ' . $path);

        try {
            new BankStatementImportProcessor($import)->process();
        } finally {
            $this->assertSame([], array_diff(glob($pattern) ?: [], $before));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_temporary_file_creation_failure_closes_the_statement_stream(): void
    {
        require __DIR__ . '/../../Fixtures/statement-temp-file.php';

        $import = BankStatementImport::factory()->create();
        $stream = fopen('php://memory', 'r');
        $disk = $this->createStub(Filesystem::class);
        $disk->method('exists')->willReturn(true);
        $disk->method('readStream')->willReturn($stream);
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to create a temporary file for statement parsing.');

        try {
            new BankStatementImportProcessor($import)->process();
        } finally {
            $this->assertIsClosedResource($stream);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_import_fails_if_the_local_copy_is_gone_when_the_reader_opens_it(): void
    {
        require __DIR__ . '/../../Fixtures/statement-temp-file.php';

        // The stream disappears as soon as the write handle closes.
        define('STATEMENT_TEMP_PATH', 'php://temp');
        $log = Log::spy();
        $import = BankStatementImport::factory()->create();
        Storage::fake(BankStatementConfig::statementsDisk())
            ->put(sprintf('statements/%d.csv', $import->id), "Date,Description,Amount\n01/01/2026,Test,100.00");

        $this->assertFalse(new BankStatementImportProcessor($import)->process());
        $this->assertSame(BankStatementConfig::STATUS_FAILED, $import->refresh()->status);
        $this->assertCount(0, $import->importedTransactions);
        $log->shouldHaveReceived('error')->once()->with('Bank statement parsing failed', [
            'import_id' => $import->id,
            'error' => 'CSV file not found - CSV file not found: php://temp',
        ]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_reader_failure_still_removes_the_local_statement(): void
    {
        require __DIR__ . '/../../Fixtures/statement-temp-file.php';
        $path = tempnam(sys_get_temp_dir(), 'unreadable_');
        $this->assertIsString($path);
        define('STATEMENT_TEMP_PATH', $path);
        define('FAIL_STATEMENT_READ', $path);
        $import = BankStatementImport::factory()->create();
        Storage::fake('local')->put(BankStatementConfig::statementPath($import->id), 'CSV');

        try {
            $this->assertFalse(new BankStatementImportProcessor($import)->process());
            $this->assertTrue($import->refresh()->isFailed());
            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_partial_copy_is_removed_and_the_import_is_retryable(): void
    {
        require __DIR__ . '/../../Fixtures/statement-temp-file.php';
        $path = tempnam(sys_get_temp_dir(), 'partial_');
        $this->assertIsString($path);
        define('STATEMENT_TEMP_PATH', $path);
        define('FAIL_STATEMENT_COPY', true);
        $import = BankStatementImport::factory()->create();
        Storage::fake('local')->put(BankStatementConfig::statementPath($import->id), 'CSV');
        try {
            new BankStatementImportProcessor($import)->process();
            $this->fail('Failed copies must trigger a retry.');
        } catch (RuntimeException $error) {
            $this->assertSame('Unable to copy the statement to a temporary file.', $error->getMessage());
            $this->assertFileDoesNotExist($path);
            $this->assertTrue($import->refresh()->isUploaded());
        }
    }

    public function test_cleans_up_temporary_file_after_processing(): void
    {
        $tempPattern = sys_get_temp_dir() . '/statement_*';
        $before = glob($tempPattern) ?: [];

        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Amount\n01/01/2026,Test Transaction,100.50";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $result = new BankStatementImportProcessor($import)->process();

        $this->assertTrue($result);

        // The local temp copy used for parsing must be removed once parsing finishes.
        $after = glob($tempPattern) ?: [];
        $this->assertSame([], array_diff($after, $before), 'Temporary statement file was not cleaned up.');
    }

    public function test_is_idempotent(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description,Amount\n01/01/2026,Test Transaction,100.50";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);

        // Parse twice
        $result1 = $bankStatementImportProcessor->process();
        $result2 = $bankStatementImportProcessor->process();

        $this->assertTrue($result1);
        $this->assertTrue($result2);

        // Should not create duplicate imported transactions
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertCount(1, $fresh->importedTransactions);
    }

    public function test_fails_when_bank_profile_missing(): void
    {
        $log = Log::spy();

        $user = User::factory()->create();
        $import = BankStatementImport::factory()->for($user)->create([
            'bank_profile_id' => null,
        ]);

        $csvContent = "Date,Description,Amount\n01/01/2026,Test Transaction,100.50";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertFalse($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_FAILED, $fresh->status);
        $this->assertCount(0, $import->importedTransactions);

        $log->shouldHaveReceived('error')
            ->once()
            ->with('Bank statement parsing failed', [
                'import_id' => $import->id,
                'error' => 'Bank profile is required for parsing',
            ]);
    }

    public function test_returns_true_when_claim_fails_but_import_is_already_parsed(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        // Create the import in STATUS_UPLOADED so the early-exit check is bypassed.
        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create([
            'status' => BankStatementConfig::STATUS_UPLOADED,
        ]);

        // Simulate another worker having already finished: update the DB record to STATUS_PARSED
        // directly, without touching the in-memory $import model.
        BankStatementImport::where('id', $import->id)->update(['status' => BankStatementConfig::STATUS_PARSED]);

        // $import still reports STATUS_UPLOADED in memory, so isParsed()/isCommitted() return false
        // and we proceed to the atomic claim. The claim finds no claimable rows (status is already
        // PARSED), sets $claimed = 0, then refresh() reveals isParsed() = true → returns true.
        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);
    }

    public function test_skips_processing_when_status_is_parsing(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);
        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create([
            'status' => BankStatementConfig::STATUS_PARSING,
        ]);

        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), "Date,Description,Amount\n01/01/2026,Test,100.00");

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        // STATUS_PARSING is treated as "already claimed by another worker" — skip, not an error.
        $this->assertFalse($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_PARSING, $fresh->status);
        $this->assertCount(0, $fresh->importedTransactions);
    }

    public function test_can_reprocess_after_failed_status(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);
        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create([
            'status' => BankStatementConfig::STATUS_FAILED,
        ]);

        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), "Date,Description,Amount\n01/01/2026,Test,100.00");

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_PARSED, $fresh->status);
        $this->assertCount(1, $fresh->importedTransactions);
    }

    public function test_reprocessing_after_failed_clears_orphaned_rows(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);
        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create([
            'status' => BankStatementConfig::STATUS_FAILED,
        ]);

        // Simulate orphaned rows left by a previous failed attempt
        $import->importedTransactions()->create([
            'date' => '2026-01-01',
            'description' => 'ORPHANED ROW',
            'amount' => 99.00,
            'hash' => 'orphaned-hash',
            'original_hash' => 'orphaned-hash',
            'is_duplicate' => false,
            'is_committed' => false,
        ]);

        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), "Date,Description,Amount\n01/01/2026,Test,100.00");

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $bankStatementImportProcessor->process();

        // Orphaned rows cleared; only the freshly parsed row should exist.
        $freshImport = $import->fresh();
        $this->assertNotNull($freshImport);
        $transactions = $freshImport->importedTransactions;
        $this->assertCount(1, $transactions);
        $firstTx = $transactions->first();
        $this->assertInstanceOf(ImportedTransaction::class, $firstTx);
        $this->assertEquals('TEST', $firstTx->description);
    }

    public function test_handles_missing_amount_columns(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'config' => [
                'columns' => ['date' => 0, 'description' => 1], // No amount, debit, or credit columns
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();

        $csvContent = "Date,Description\n01/01/2026,Transaction Without Amount";
        Storage::fake('local');
        Storage::put(sprintf('statements/%d.csv', $import->id), $csvContent);

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $result = $bankStatementImportProcessor->process();

        $this->assertTrue($result);
        $fresh = $import->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals(BankStatementConfig::STATUS_PARSED, $fresh->status);

        // Should not create any transactions because amount is null
        $this->assertCount(0, $import->importedTransactions);
    }

    public function test_parse_rows_logs_warning_and_skips_row_when_parser_throws(): void
    {
        $log = Log::spy();

        $user = User::factory()->create();
        $profile = BankProfile::factory()->create([
            'statement_type' => 'bank',
            'config' => [
                'columns' => ['date' => 0, 'description' => 1, 'amount' => 2],
                'date_format' => 'd/m/Y',
                'has_header' => true,
            ],
        ]);

        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();
        $bankStatementImportProcessor = new BankStatementImportProcessor($import);

        // Create a BankProfile subclass that throws when config is accessed,
        // causing TransactionRowParser::parseRow() to throw an Exception.
        $brokenProfile = new class() extends BankProfile
        {
            public function getAttribute($key): mixed
            {
                if ($key === 'config') {
                    throw new RuntimeException('DB error');
                }

                return parent::getAttribute($key);
            }
        };

        $transactionRowParser = new TransactionRowParser($brokenProfile);

        // Invoke the private parseRows method via reflection.
        $reflectionMethod = new ReflectionMethod($bankStatementImportProcessor, 'parseRows');
        $result = $reflectionMethod->invoke($bankStatementImportProcessor, [['01/01/2026', 'Test', '100.50']], $transactionRowParser);

        $this->assertCount(0, $result);
        $log->shouldHaveReceived('warning')
            ->once()
            ->with('Failed to parse CSV row', Mockery::on(fn ($ctx): bool => $ctx['import_id'] === $import->id
                && $ctx === ['import_id' => $import->id, 'row_number' => 0, 'reason' => 'Unreadable row']));
    }
}
