<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Budgets\BudgetManager;
use App\Livewire\NetWorth\NetWorthTracker;
use App\Livewire\Reports\ReportsHub;
use App\Livewire\Statements\StatementImportReview;
use App\Livewire\Transactions\TransactionManager;
use App\Livewire\UpcomingPayments;
use App\Models\BankStatementImport;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ImportedTransaction;
use App\Models\NetWorthEntry;
use App\Models\PlannedPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BankStatement\DuplicateDetector;
use App\Support\BankStatementConfig;
use App\Support\TransactionReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

final class DailyUseTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-17 12:00');
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_snapshot_save_includes_pending_rows_and_blocks_incomplete_or_conflicting_drafts(): void
    {
        $form = Livewire::test(NetWorthTracker::class)->call('openModal')
            ->set('newAssetCategory', 'Cash ISA')->set('newAssetAmount', '1500')
            ->set('newLiabilityCategory', 'Card')->call('save')->assertHasErrors('newLiabilityAmount')
            ->set('newLiabilityAmount', '20.50')->call('save')->assertHasNoErrors();
        $entry = NetWorthEntry::sole();
        $this->assertSame('1479.50', $entry->net_worth);
        $this->assertCount(2, $entry->lineItems);

        $form->call('openModal')->set('newAssetCategory', 'Wallet')->set('newAssetAmount', '200')
            ->call('save')->assertHasErrors('save')->assertSet('conflictingEntryId', $entry->id)
            ->assertSee('Edit existing snapshot')
            ->set('date', '2026-12-16')->assertSet('conflictingEntryId', null)
            ->call('save')->assertHasNoErrors();
        $this->assertSame('1479.50', $entry->refresh()->net_worth);
        $this->assertDatabaseCount('net_worth_entries', 2);
    }

    public function test_review_requires_choices_for_existing_payments_and_rechecks_before_importing(): void
    {
        Storage::fake(BankStatementConfig::statementsDisk());
        $manual = $this->expense('2026-12-10', 'Lunch', 12);
        $rent = $this->expense('2026-11-10', 'Rent', 700, 'monthly');
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $first = $this->stage($import, 'LUNCH', -12);
        $second = $this->stage($import, 'RENT', -700);
        $review = Livewire::test(StatementImportReview::class, ['importId' => $import->id]);
        $review->assertViewHas('unresolved', 2)->assertSee('Matches a recurring payment')->assertDontSee('Possible match in this file');
        $review->call('commitImport')->assertHasErrors('commit')
            ->call('resolveMatch', $first->id, true)->call('resolveMatch', $second->id, false)
            ->assertViewHas('unresolved', 0)->assertViewHas('summary', fn ($s): bool => $s['new_transactions'] === 1);
        $this->assertFalse($first->refresh()->is_duplicate);

        $manual->delete();
        $review->call('commitImport')->assertHasErrors('commit');
        $this->assertSame(1, Transaction::count());
        $this->expense('2026-12-10', 'Lunch', 12);
        $review->call('$refresh')->assertViewHas('unresolved', 1);
        $review->call('resolveMatch', $first->id, true)->call('commitImport')->assertRedirect(route('statements.import'));
        $this->assertTrue($first->refresh()->is_duplicate);
        $this->assertTrue($second->refresh()->is_committed);
        $this->assertSame(3, Transaction::count());
        $this->assertTrue($rent->refresh()->is_recurring);
    }

    public function test_review_ignores_exceptions_other_users_and_opposite_directions_and_preserves_identical_siblings(): void
    {
        $rent = $this->expense('2026-11-10', 'Rent', 700, 'monthly');
        $rent->occurrenceExceptions()->create(['date' => '2026-12-10']);
        $this->expense('2026-12-10', 'Cafe', 8.50)->update(['type' => 'income']);
        Transaction::factory()->for(User::factory())->create(['date' => '2026-12-10', 'type' => 'expense', 'amount' => 8.50, 'description' => 'Cafe']);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $this->stage($import, 'RENT', -700);
        $coffee = $this->stage($import, 'CAFE', -8.50);
        $this->stage($import, 'CAFE', -8.50);
        $food = Category::factory()->for($this->user)->expense()->create(['name' => 'Food']);
        Category::factory()->for($this->user)->expense()->create(['parent_id' => $food->id]);
        $review = Livewire::test(StatementImportReview::class, ['importId' => $import->id]);
        $review->assertViewHas('unresolved', 0);
        $review->call('editTransaction', $coffee->id)
            ->call('updateTransaction')->assertHasNoErrors()
            ->assertViewHas('summary', fn ($s): bool => $s['possible_duplicates'] === 2 && $s['new_transactions'] === 3);
        $review->call('updateCategory', $coffee->id, $food->id)->call('$refresh')
            ->assertSeeHtml('value="' . $food->id . '" selected>Food</option>');
        $this->assertFalse($coffee->refresh()->is_duplicate);
    }

    public function test_occurrence_edit_preserves_the_series_and_switching_scope_restores_the_schedule(): void
    {
        $series = $this->expense('2026-07-07', 'Groceries', 112.50, 'weekly');
        $series->update(['recurring_until' => '2027-01-31']);
        Livewire::test(TransactionManager::class)->call('edit', $series->id, '2026-12-29')
            ->assertSet('editScope', 'only')->assertSet('date', '2026-12-29')
            ->set('editScope', 'series')->assertSet('frequency', 'weekly')->assertSet('date', '2026-07-07')
            ->assertSet('recurring_until', '2027-01-31')->set('editScope', 'only')
            ->set('amount', '95')->call('save')->assertHasNoErrors();
        $this->assertSame('112.50', $series->refresh()->amount);
        $this->assertSame(1, $series->occurrenceExceptions()->count());
        $december = TransactionReport::projectedForMonth($this->user->id, 12, 2026);
        $this->assertCount(5, $december);
        $this->assertSame('95.00', $december->sole(fn ($row): bool => $row->date->day === 29)->amount);
    }

    public function test_future_edit_preserves_historical_amounts_the_end_date_and_skipped_dates(): void
    {
        $series = $this->expense('2026-07-07', 'Groceries', 100, 'weekly');
        $series->update(['recurring_until' => '2027-01-31']);
        $series->occurrenceExceptions()->create(['date' => '2027-01-05']);
        Livewire::test(TransactionManager::class)->call('edit', $series->id, '2026-12-29')
            ->set('editScope', 'future')->assertSet('date', '2026-12-29')
            ->set('amount', '90')->call('save')->assertHasNoErrors();
        $this->assertSame('2026-12-28', $series->refresh()->recurring_until?->toDateString());
        $this->assertSame('100.00', $series->amount);
        $future = Transaction::whereKeyNot($series->id)->sole();
        $this->assertSame('2027-01-31', $future->recurring_until?->toDateString());
        $this->assertSame('90.00', $future->amount);
        $this->assertSame([12, 19, 26], $future->projectOccurrencesForMonth(1, 2027)->pluck('date.day')->all());
    }

    public function test_splitting_in_a_short_month_preserves_the_calendar_day_and_preview(): void
    {
        $series = $this->expense('2026-01-31', 'Rent', 700, 'monthly');
        Livewire::test(TransactionManager::class)->call('edit', $series->id, '2026-02-28')
            ->set('editScope', 'future')->set('amount', '750')->assertSee('31 Mar 2026')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('2026-03-31', TransactionReport::projectedForMonth($this->user->id, 3, 2026)->sole()->date->toDateString());
    }

    public function test_budget_setup_keeps_the_draft_and_filtering_preserves_overall_month_totals(): void
    {
        $form = Livewire::test(BudgetManager::class)->call('openModal')
            ->assertSee('Create category')->set('amount', '120')
            ->set('newCategoryName', 'Shares')->set('newCategoryTreatment', 'investment')->assertSee('Monthly target (£)')
            ->call('createCategory')->assertHasNoErrors()->assertSet('amount', '120')
            ->assertSet('category_id', Category::sole()->id)->call('save')->assertHasNoErrors();
        $travel = Category::factory()->for($this->user)->expense()->create();
        $food = Category::factory()->for($this->user)->expense()->create();
        Budget::create(['user_id' => $this->user->id, 'category_id' => $food->id, 'month' => 12, 'year' => 2026, 'amount' => 950]);
        $form->set('filterCategory', $travel->id)->assertSee('Clear filter')
            ->assertSee('No budget for this category in December 2026.')
            ->assertViewHas('budgetTotals', fn ($t): bool => $t['planned'] === 95000)
            ->assertViewHas('investmentTotals', fn ($t): bool => $t['target'] === 12000);
        $form->call('openModal')->assertSet('category_id', $travel->id);
    }

    public function test_signed_search_starts_in_month_and_saved_entries_can_be_revealed(): void
    {
        $this->expense('2026-12-24', 'Train', 112.50);
        $this->expense('2026-12-01', 'Refund', 112.50)->update(['type' => 'income']);
        $this->expense('2026-11-24', 'Older ticket', 112.50);
        Livewire::test(TransactionManager::class)->set('search', '−£112.50')
            ->assertSee('Train')->assertDontSee('Older ticket')->assertDontSee('Refund')
            ->set('search', '+£112.50')->assertSee('Refund')->assertDontSee('Train')
            ->set('search', '-112.50')->set('searchScope', 'history')->assertSee('Older ticket')->assertDontSee('Train')
            ->dispatch('period-changed', month: 12, year: 2026)->assertSet('search', '-112.50')->assertSee('Train')
            ->call('openModal')->set('date', '2026-11-15')->set('description', 'Outside filter')->set('amount', '10')
            ->call('save')->assertHasNoErrors()->assertSee('View saved entry')->assertDontSee('Outside filter')
            ->call('viewSavedEntry')->assertSet('search', '')->assertSet('periodMonth', 11)->assertSee('Outside filter')
            ->assertDispatched('reveal-saved-entry');
        $this->assertSame(11, $this->user->refresh()->selected_month);
    }

    public function test_category_subtotals_and_reports_follow_the_period(): void
    {
        $category = Category::factory()->for($this->user)->expense()->create();
        $this->expense('2026-12-10', 'A', 12)->update(['category_id' => $category->id]);
        $this->expense('2026-12-26', 'B', 20)->update(['category_id' => $category->id]);
        $this->expense('2026-11-30', 'November', 200);
        Livewire::test(TransactionManager::class)->set('filterParentCategory', $category->id)
            ->assertViewHas('subtotals', fn ($t): bool => $t['actual']['spending'] === 1200 && $t['projected']['spending'] === 3200);
        $this->user->setSelectedPeriod(11, 2026);
        NetWorthEntry::factory()->for($this->user)->create(['date' => '2026-12-01']);
        $reports = Livewire::test(ReportsHub::class);
        $reports->assertSet('comparison.currentThrough', '2026-11-30')
            ->assertSet('comparison.current.spending', 20000)->assertViewHas('snapshot', fn ($snapshot): bool => $snapshot === null);
        $reports->dispatch('period-changed', month: 12, year: 2026)->assertSet('comparison.current.spending', 3200)
            ->set('transactionMode', 'actual')->assertSet('comparison.current.spending', 1200);
    }

    public function test_return_to_month_from_recorded_dates_keeps_search_and_uses_the_visible_date_for_entry(): void
    {
        $this->user->setSelectedPeriod(11, 2026);
        $this->expense('2026-11-22', 'Train', 32);
        $this->expense('2026-12-12', 'Train again', 40);
        Livewire::withQueryParams(['scope' => 'all'])->test(TransactionManager::class)
            ->assertSet('searchScope', 'history')->set('search', 'Train')
            ->assertSee('Train again')->set('searchScope', 'month')
            ->assertSet('scope', 'month')->assertSet('search', 'Train')
            ->assertDontSee('View selected month')->assertDontSee('Train again')
            ->call('openModal')->assertSet('date', '2026-11-01')
            ->call('clearSearch')->assertSet('scope', 'month')->assertDontSee('Train again');
    }

    public function test_saving_transfers_reconcile_the_filtered_ledger_without_affecting_spending(): void
    {
        $saving = Category::factory()->for($this->user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        $this->expense('2026-12-10', 'Rainy day', 50)->update(['category_id' => $saving->id]);
        $this->expense('2026-12-21', 'Holiday fund', 75)->update(['category_id' => $saving->id]);
        $this->expense('2026-12-07', 'Book', 10);
        $ledger = Livewire::test(TransactionManager::class)->set('filterType', 'expense');
        $ledger->assertSee('Savings transfers')->assertSee('£125.00')
            ->assertViewHas('subtotals', fn (array $totals): bool => $totals['actual']['transfers'] === 5000
                && $totals['projected']['transfers'] === 12500 && $totals['projected']['spending'] === 1000);
        $ledger->set('filterParentCategory', $saving->id)->assertSee('Savings transfers')->assertDontSee('Book');
        $ledger->set('filterType', 'income')->assertViewHas('subtotals', fn ($totals): bool => $totals === null);
    }

    public function test_record_payment_only_advances_once_and_does_not_allow_a_stale_duplicate(): void
    {
        $plan = PlannedPayment::create(['user_id' => $this->user->id, 'name' => 'Water', 'amount' => '180', 'first_due_on' => '2026-12-10', 'frequency' => 'quarterly']);
        $category = Category::factory()->for($this->user)->expense()->create();
        $stale = Livewire::test(UpcomingPayments::class)->call('openRecord', $plan->id, '2026-12-10');
        Livewire::test(UpcomingPayments::class)->call('openRecord', $plan->id, '2026-12-10')
            ->assertSet('paidAmount', '180.00')->assertSet('paidOn', '2026-12-17')
            ->set('paidCategory', $category->id)->set('paidAmount', '171.25')
            ->call('recordPayment')->assertHasNoErrors()->assertSet('statusUndoId', null);
        $stale->call('recordPayment')->assertSee('already moved');
        $expense = Transaction::sole();
        $this->assertSame('171.25', $expense->amount);
        $this->assertSame($category->id, $expense->category_id);
        $this->assertSame(1, $plan->refresh()->completed_occurrences);
    }

    private function expense(string $date, string $description, float $amount, ?string $frequency = null): Transaction
    {
        return $this->user->transactions()->create(['date' => $date, 'description' => $description, 'amount' => $amount, 'frequency' => $frequency] + [
            'type' => 'expense', 'is_recurring' => $frequency !== null,
        ]);
    }

    private function stage(BankStatementImport $import, string $description, float $amount): ImportedTransaction
    {
        $date = '2026-12-10';
        $hash = new DuplicateDetector($this->user->id)->generateTransactionHash($this->user->id, $date, $amount, $description);

        return ImportedTransaction::factory()->for($import, 'bankStatementImport')->create(['date' => $date, 'description' => $description, 'amount' => $amount, 'hash' => $hash] + [
            'is_duplicate' => false, 'original_hash' => $hash,
        ]);
    }
}
