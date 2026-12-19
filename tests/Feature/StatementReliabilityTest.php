<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ParseBankStatementJob;
use App\Livewire\Statements\StatementImportReview;
use App\Models\BankProfile;
use App\Models\BankStatementImport;
use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BankStatement\BankStatementImportProcessor;
use App\Support\BankStatement\DuplicateDetector;
use App\Support\BankStatementConfig;
use App\Support\StatementImportCommitter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class StatementReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private function upload(): BankStatementImport
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->for($user)->create([
            'config' => ['columns' => ['date' => 0, 'description' => 1, 'amount' => 2], 'date_format' => 'Y-m-d', 'has_header' => true],
            'statement_type' => 'bank',
        ]);

        return BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();
    }

    public function test_retry_after_a_failed_read_releases_claim_and_reports_bad_records_safely(): void
    {
        $import = $this->upload();
        $path = BankStatementConfig::statementPath($import->id);
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        fwrite($stream, "Day,Store,Amount\n2026-02-29,PRIVATE,10\n\n2026-02-28,Shop,0.01\n2026-02-28,Other,12x\n");
        rewind($stream);
        $disk = $this->createStub(Filesystem::class);
        Storage::shouldReceive('disk')->with(BankStatementConfig::statementsDisk())->twice()->andReturn($disk);
        $disk->method('exists')->willReturn(true);
        $disk->method('readStream')->willReturn(null, $stream);
        $job = new ParseBankStatementJob($import->id);
        try {
            $job->handle();
            $this->fail('The first storage error must reach the queue.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($path, $e->getMessage());
        }

        $this->assertTrue($import->refresh()->isUploaded());
        $this->assertNull($import->parse_token);
        $job->handle();
        $this->assertTrue($import->refresh()->isParsed());
        $this->assertNull($import->parse_token);
        $this->assertSame([2 => 'Invalid date', 5 => 'Invalid amount'], $import->rejected_rows);
        $this->assertSame('0.01', $import->importedTransactions()->sole()->amount);
        Livewire::actingAs($import->user)->test(StatementImportReview::class, ['importId' => $import->id])
            ->assertSee('2 CSV rows rejected')->assertSee('Row 2 · Invalid date')
            ->assertSee('Row 5 · Invalid amount')->assertDontSee('PRIVATE');
    }

    public function test_expired_claim_is_recoverable_and_late_failure_does_not_undo_success(): void
    {
        $import = $this->upload();
        $this->freezeTime();
        $import->update(['status' => 'parsing']);
        $job = new ParseBankStatementJob($import->id);
        Storage::fake('local')->put(BankStatementConfig::statementPath($import->id), "Date,Description,Amount\n2026-01-01,Coffee,2");
        $start = now();
        $this->travelTo($start->copy()->addSeconds(59));
        $job->failed(new RuntimeException());
        $this->assertTrue($import->refresh()->isParsing());
        $job->handle();
        $this->assertTrue($import->refresh()->isParsing());
        $this->travelTo($start->copy()->addSeconds(60));
        $job->handle();
        $this->assertTrue($import->refresh()->isParsed());
        $this->assertCount(1, $import->importedTransactions);
        $job->failed(new RuntimeException());
        $this->assertTrue($import->refresh()->isParsed());
        $import->update(['status' => 'committed']);
        $job->failed(new RuntimeException());
        $this->assertTrue($import->refresh()->isCommitted());
        $import->update(['status' => 'parsing']);
        $this->travelTo($start->copy()->addSeconds(120));
        $job->failed(new RuntimeException());
        $this->assertTrue($import->refresh()->isFailed());
    }

    public function test_replaced_worker_cannot_publish_staged_rows(): void
    {
        $import = $this->upload();
        $token = (string) Str::uuid();
        $disk = $this->createStub(Filesystem::class);
        Storage::shouldReceive('disk')->andReturn($disk);
        $disk->method('exists')->willReturn(true);
        $disk->method('readStream')->willReturnCallback(function () use ($import, $token) {
            $actual = $import->fresh();
            $this->assertInstanceOf(BankStatementImport::class, $actual);
            $this->assertTrue($actual->isParsing());
            $this->assertNotNull($actual->parse_token);
            $actual->forceFill(['parse_token' => $token])->save();

            return fopen('php://memory', 'r');
        });
        $this->assertFalse(new BankStatementImportProcessor($import)->process());
        $this->assertSame($token, $import->refresh()->parse_token);
        $this->assertTrue($import->isParsing());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_cancelled_upload_cannot_suppress_a_purchase(bool $cancelBeforeReview): void
    {
        Storage::fake('local');
        $source = $this->upload();
        $second = $source->replicate();
        $second->save();
        $row = ['date' => '2026-04-01', 'description' => 'COFFEE', 'amount' => '-3.45'];
        $detector = new DuplicateDetector($source->user_id);
        foreach ([$source, $second] as $import) {
            Storage::put(BankStatementConfig::statementPath($import->id), "Date,Store,Amount\n2026-04-01,Coffee,-3.45\n");
            $this->assertTrue(new BankStatementImportProcessor($import)->process());
        }

        $this->assertTrue($second->importedTransactions()->sole()->provisional_duplicate);
        if ($cancelBeforeReview) {
            $source->delete();
            $this->assertFalse($detector->detectDuplicates([$row])[0]['is_duplicate']);
        }
        $review = Livewire::actingAs($second->user)->test(StatementImportReview::class, ['importId' => $second->id]);
        if (!$cancelBeforeReview) {
            $review->assertSee('Duplicate · skipped');
            $source->delete();
            $review->call('commitImport')->assertHasErrors('commit');
            $this->assertDatabaseCount('transactions', 0);
        }
        $review->assertDontSee('Duplicate · skipped')->call('commitImport')->assertRedirect();
        $this->assertSame('3.45', Transaction::sole()->amount);
        $this->assertTrue($detector->detectDuplicates([$row])[0]['is_duplicate']);
    }

    public function test_restoring_a_duplicate_in_another_tab_requires_fresh_confirmation(): void
    {
        Storage::fake('local');
        $import = $this->upload();
        $import->update(['status' => 'parsed']);
        $source = $import->replicate();
        $source->save();
        $copy = ImportedTransaction::factory()->for($source)->create();
        ImportedTransaction::factory()->for($import)->create([
            'hash' => $copy->hash, 'is_duplicate' => true, 'provisional_duplicate' => true,
        ]);
        $review = Livewire::actingAs($import->user)->test(StatementImportReview::class, ['importId' => $import->id]);
        $review->assertSee('Duplicate · skipped');
        $source->delete();
        Livewire::test(StatementImportReview::class, ['importId' => $import->id])->assertDontSee('Duplicate · skipped');
        $review->call('commitImport')->assertHasErrors('commit')->assertDontSee('Duplicate · skipped');
        $this->assertDatabaseCount('transactions', 0);
        $review->call('commitImport')->assertRedirect();
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_changing_direction_deselects_a_newly_skipped_row_and_rechecks_it_on_commit(): void
    {
        $import = $this->upload();
        $import->update(['status' => 'parsed']);
        $row = ImportedTransaction::factory()->for($import)->create(['amount' => '10.00']);
        $hash = new DuplicateDetector($import->user_id)->generateTransactionHash(
            $import->user_id, $row->date, '-10.00', $row->description,
        );
        $source = $import->replicate();
        $source->save();
        ImportedTransaction::factory()->for($source)->create(['hash' => $hash]);
        Livewire::actingAs($import->user)->test(StatementImportReview::class, ['importId' => $import->id])
            ->set('selectedTransactionIds', [$row->id])->call('updateType', $row->id, 'expense')
            ->assertSet('selectedTransactionIds', [])->assertSee('Duplicate · skipped');
        $this->assertTrue($row->refresh()->provisional_duplicate);
        $this->assertSame($hash, $row->hash);
        $this->assertFalse(new StatementImportCommitter($import)->commit([$row->id => ['skip' => true, 'token' => 'obsolete']]));
        $this->assertTrue($import->refresh()->isParsed());
    }

    public function test_page_selection_and_filter_reset_preserve_whole_import_scope(): void
    {
        Storage::fake('local');
        $import = $this->upload();
        $import->update(['status' => 'parsed']);
        $rows = ImportedTransaction::factory(26)->for($import)->create(['date' => '2026-01-02', 'amount' => '0.01']);
        $last = $rows->last();
        $this->assertInstanceOf(ImportedTransaction::class, $last);
        $review = Livewire::actingAs($import->user)->test(StatementImportReview::class, ['importId' => $import->id]);
        $review->assertSee('Showing 1–25 of 26 transactions')->assertSee('Page 1 of 2')
            ->assertViewHas('transactions', fn ($items): bool => $items->modelKeys() === $rows->take(25)->modelKeys());
        $review->call('nextPage')->assertSee('Showing 26–26 of 26 transactions')
            ->assertViewHas('transactions', fn ($items): bool => $items->sole()->is($last));
        $review->call('toggleVisibleSelection', [$last->id])->call('previousPage')
            ->assertSet('selectedTransactionIds', [$last->id])
            ->call('nextPage')->set('viewFilter', 'needs_attention')
            ->assertSee('Page 1 of 2')->assertSet('selectedTransactionIds', [])
            ->call('nextPage')->call('confirmDeleteTransaction', $last->id)->call('deleteTransaction')
            ->assertSet('paginators.page', 1)->assertDontSee('Page 2 of 2')
            ->assertViewHas('summary', fn ($summary): bool => $summary['total_amount'] === '0.25');
        $review->call('commitImport')->assertRedirect();
        $this->assertDatabaseCount('transactions', 25);
    }

    #[TestWith([1])]
    #[TestWith([100])]
    #[TestWith([1000])]
    public function test_database_work_is_bounded_per_chunk(int $count): void
    {
        Storage::fake('local');
        $import = $this->upload();
        $import->update(['status' => 'parsed']);
        $input = array_map(static fn (int $n): array => [
            'date' => '2026-05-01', 'description' => "Row $n", 'amount' => '-0.03',
        ], range(1, $count));
        DB::enableQueryLog();
        $rows = new DuplicateDetector($import->user_id)->detectDuplicates($input);
        $this->assertCount(2, DB::getQueryLog());
        ImportedTransaction::insert(array_map(static fn (array $row): array => $row + ['import_id' => $import->id], $rows));
        DB::flushQueryLog();
        $this->assertTrue(new StatementImportCommitter($import)->commit());
        $this->assertLessThanOrEqual(8, count(DB::getQueryLog()));
        DB::disableQueryLog();
        $this->assertSame($count, Transaction::count());
        $this->assertSame($count, $import->importedTransactions()->where('is_committed', true)->count());
        $this->assertDatabaseHas('transactions', [
            'source_import_id' => $import->id, 'type' => 'expense', 'amount' => '0.03', 'user_id' => $import->user_id,
            'hash' => sha1("{$import->user_id}|2026-05-01|-0.03|Row 1"),
        ]);
    }

    public function test_false_deletion_retries_after_commit_and_only_on_the_correct_disk(): void
    {
        $import = $this->upload();
        $import->update(['status' => 'parsed']);
        $path = BankStatementConfig::statementPath($import->id);
        Storage::shouldReceive('disk')->with(BankStatementConfig::statementsDisk())->times(3)->andReturnSelf();
        Storage::shouldReceive('exists')->with($path)->times(3)->andReturn(true);
        Storage::shouldReceive('delete')->with($path)->times(3)->andReturnUsing(function () use ($import): bool {
            $this->assertTrue($import->refresh()->isCommitted());
            $this->assertSame(1, DB::transactionLevel());

            return false;
        });

        $this->assertTrue(new StatementImportCommitter($import)->commit());
    }

    public function test_hash_batches_exclude_own_import_skips_failed_and_foreign_imports(): void
    {
        $source = $this->upload();
        $other = $this->upload();
        $detector = new DuplicateDetector($source->user_id);
        $row = ['date' => '2026-05-01', 'description' => 'Tea', 'amount' => '2.30'];
        $hash = sha1("{$source->user_id}|2026-05-01|2.30|Tea");
        $copy = ImportedTransaction::factory()->for($source)->create(['original_hash' => $hash]);
        ImportedTransaction::factory()->for($other)->create(['hash' => $hash]);
        $this->assertFalse($detector->detectDuplicates([$row], $source->id)[0]['is_duplicate']);
        $this->assertTrue($detector->detectDuplicates([$row])[0]['is_duplicate']);
        $source->update(['status' => 'failed']);
        $this->assertFalse($detector->detectDuplicates([$row])[0]['is_duplicate']);
        $source->update(['status' => 'parsed']);
        $copy->update(['is_duplicate' => true]);
        $this->assertFalse($detector->isDuplicateExcluding($hash));
    }
}
