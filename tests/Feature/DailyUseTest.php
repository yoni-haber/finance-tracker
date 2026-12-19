<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Budgets\BudgetManager;
use App\Livewire\NetWorth\NetWorthTracker;
use App\Livewire\PeriodSelector;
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
use App\Support\StatementImportCommitter;
use App\Support\TransactionEditor;
use App\Support\TransactionReport;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

        $writes = 0;
        NetWorthEntry::creating(static function () use (&$writes): void {
            $writes++;
        });
        $form->call('openModal')->set('newAssetCategory', 'Wallet')->set('newAssetAmount', '200')
            ->call('save')->assertHasErrors('save')->assertSet('conflictingEntryId', $entry->id)
            ->assertSee('Edit existing snapshot')
            ->set('date', '2026-12-16')->assertHasNoErrors('save')->assertSet('conflictingEntryId', null)
            ->call('save')->assertHasNoErrors();
        $this->assertSame(1, $writes);
        $this->assertSame('1479.50', $entry->refresh()->net_worth);
        $this->assertDatabaseCount('net_worth_entries', 2);
    }

    public function test_changing_the_date_clears_only_the_snapshot_conflict_error(): void
    {
        $tracker = new NetWorthTracker();
        $tracker->addError('save', 'A snapshot already exists on this date.');
        $tracker->addError('newAssetAmount', 'Enter an amount.');
        $tracker->updatedDate();

        $this->assertFalse($tracker->getErrorBag()->has('save'));
        $this->assertTrue($tracker->getErrorBag()->has('newAssetAmount'));
    }

    public function test_resolving_a_match_clears_the_commit_error_without_dismissing_other_feedback(): void
    {
        $this->expense('2026-12-10', 'Travel', 25);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $row = $this->stage($import, 'TRAVEL', -25);
        $review = new StatementImportReview();
        $review->mount($import->id);
        $review->addError('commit', 'Review any outstanding matches.');
        $review->addError('bulk_assign', 'Choose a category.');
        $review->resolveMatch($row->id, true);

        $this->assertFalse($review->getErrorBag()->has('commit'));
        $this->assertTrue($review->getErrorBag()->has('bulk_assign'));
    }

    public function test_editing_only_the_amount_or_date_rechecks_matches_against_other_files(): void
    {
        $prior = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $this->stage($prior, 'TRAVEL', -25);
        $this->stage($prior, 'LUNCH', -12);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $travel = $this->stage($import, 'TRAVEL', -24);
        $lunch = $this->stage($import, 'LUNCH', -12);
        $lunch->update(['date' => '2026-12-09']);
        $review = Livewire::test(StatementImportReview::class, ['importId' => $import->id]);
        $review->call('editTransaction', $travel->id)->set('editForm.amount', '25')
            ->call('updateTransaction')->assertHasNoErrors();
        $this->assertTrue($travel->refresh()->is_duplicate);
        $review->call('editTransaction', $lunch->id)->set('editForm.date', '2026-12-10')
            ->call('updateTransaction')->assertHasNoErrors();
        $this->assertTrue($lunch->refresh()->is_duplicate);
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
        $review->set('selectedTransactionIds', [$first->id])->call('reviewMatches')
            ->assertDispatched('review-matches')->assertSet('viewFilter', 'possible')->assertSet('selectedTransactionIds', [])
            ->call('resolveMatch', -1, true)->assertSet('ledgerDecisions', [])
            ->call('commitImport')->assertHasErrors('commit')
            ->set('selectedTransactionIds', [$first->id, $second->id])
            ->call('resolveMatch', $first->id, true)->assertHasNoErrors()->assertSet('selectedTransactionIds', [$second->id])
            ->call('resolveMatch', $second->id, false)->assertSet('selectedTransactionIds', [$second->id])
            ->assertViewHas('unresolved', 0)->assertViewHas('summary', fn ($s): bool => $s['new_transactions'] === 1 && $s['total_amount'] == -700);
        $this->assertFalse($first->refresh()->is_duplicate);

        $manual->delete();
        $review->call('commitImport')->assertHasErrors('commit')->assertSet('ledgerDecisions', fn ($choices): bool => array_keys($choices) === [$second->id]);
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

    public function test_an_edited_future_occurrence_becomes_a_one_off_and_survives_series_deletion(): void
    {
        $series = $this->expense('2026-11-18', 'Rent', 700, 'monthly');
        $ledger = Livewire::test(TransactionManager::class)
            ->assertSee('Scheduled occurrence')->assertDontSee('Upcoming')
            ->call('edit', $series->id, '2026-12-18')->assertSee('This payment becomes a separate entry.')
            ->set('amount', '650')
            ->call('save')->assertHasNoErrors()
            ->assertSee('Upcoming · One-off')->assertDontSee('Scheduled occurrence')
            ->assertViewHas('transactions', fn ($rows): bool => $rows->sole()->amount === '650.00');

        $this->travelTo('2026-12-18 00:00');
        $ledger->call('$refresh')->assertSee('Recorded')->assertDontSee('Upcoming')
            ->dispatch('period-changed', month: 1, year: 2027)->assertSee('£700.00')
            ->call('confirmDelete', $series->id)->call('delete', true)->assertHasNoErrors();
        $remaining = Transaction::sole();
        $this->assertFalse($remaining->is_recurring);
        $this->assertSame('650.00', $remaining->amount);
        $this->assertSame('2026-12-18', $remaining->date->toDateString());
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

    public function test_opening_a_saved_entry_requires_a_current_session(): void
    {
        $ledger = new TransactionManager();
        $ledger->savedDate = '2026-11-22';
        Auth::logout();
        try {
            $ledger->viewSavedEntry();
            $this->fail('Expected the saved entry to require authentication.');
        } catch (HttpException $exception) {
            $this->assertSame(401, $exception->getStatusCode());
        }
    }

    public function test_signed_search_starts_in_month_and_saved_entries_can_be_revealed(): void
    {
        $this->expense('2026-12-24', 'Train', 112.50);
        $this->expense('2026-12-01', 'Refund', 112.50)->update(['type' => 'income']);
        $this->expense('2026-11-24', 'Older ticket', 112.50);
        $ledger = Livewire::test(TransactionManager::class)->set('search', '−£112.50')
            ->assertSee('Train')->assertDontSee('Older ticket')->assertDontSee('Refund')
            ->set('search', '+£112.50')->assertSee('Refund')->assertDontSee('Train')
            ->set('search', '-112.50')->assertDontSee('Refund')->set('searchScope', 'history')->assertSee('Older ticket')->assertDontSee('Train')
            ->dispatch('period-changed', month: 12, year: 2026)->assertSet('search', '-112.50')->assertSee('Train')
            ->call('openModal')->set('date', '2026-11-15')->set('description', 'Outside filter')->set('amount', '10')
            ->call('save')->assertHasNoErrors()->assertSee('View saved entry')->assertDontSee('Outside filter')
            ->call('viewSavedEntry')->assertSet('search', '')->assertSet('periodMonth', 11)->assertSee('Outside filter')
            ->assertDontSeeHtml('data-action-feedback')->assertSeeHtml('data-saved-row')
            ->assertDispatched('reveal-saved-entry')->assertDispatchedTo(PeriodSelector::class, 'period-changed', month: 11, year: 2026)
            ->call('$refresh')->assertDontSeeHtml('data-saved-row');
        $this->assertSame(11, $this->user->refresh()->selected_month);
        $ledger->assertSee('Back to previous results')->call('returnToResults')
            ->assertSet('search', '-112.50')->assertSet('periodMonth', 12)->assertSet('previousView', [])
            ->assertSee('Train')->assertDontSee('Outside filter')->assertDontSee('Back to previous results')
            ->assertDispatched('ledger-results-restored')->assertDispatchedTo(PeriodSelector::class, 'period-changed', month: 12, year: 2026)
            ->call('returnToResults')->assertNotDispatched('ledger-results-restored');
        $this->assertSame(12, $this->user->refresh()->selected_month);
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
            ->set('transactionMode', 'actual')->assertSet('comparison.current.spending', 1200)
            ->dispatch('period-changed', month: 11, year: 2026)->assertSet('transactionMode', 'projected')
            ->assertSet('comparison.currentThrough', '2026-11-30');

        Livewire::test(PeriodSelector::class)->assertSee('Today')->call('today')
            ->assertDispatched('period-changed', month: 12, year: 2026)->assertViewHas('isCurrent', true);
        $this->assertSame(12, $this->user->refresh()->selected_month);
    }

    public function test_return_to_month_from_recorded_dates_keeps_search_and_uses_the_visible_date_for_entry(): void
    {
        $this->user->setSelectedPeriod(11, 2026);
        $this->expense('2026-11-22', 'Train', 32);
        $this->expense('2026-12-12', 'Train again', 40);
        Livewire::withQueryParams(['scope' => 'all'])->test(TransactionManager::class)
            ->assertSet('searchScope', 'history')->call('openModal')->assertSet('date', '2026-12-17')
            ->call('resetForm')->set('search', 'Train')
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
            ->assertSet('paidAmount', '180.00')->assertSet('paidOn', '2026-12-17')->assertSee($category->name)
            ->set('paidCategory', $category->id)->set('paidAmount', '171.25')
            ->call('recordPayment')->assertHasNoErrors()->assertSet('undoPayment', null);
        $stale->call('recordPayment')->assertSee('already moved')->assertSet('undoPayment', null)
            ->call('openRecord', $plan->id, '2026-12-10')->assertNotDispatched('open-record-payment')
            ->assertSee('already moved')->call('recordPayment')->assertNotDispatched('close-record-payment');
        $expense = Transaction::sole();
        $this->assertSame('Water', $expense->description);
        $this->assertSame('2026-12-17', $expense->date->toDateString());
        $this->assertSame('expense', $expense->type);
        $this->assertFalse($expense->is_recurring);
        $this->assertSame('171.25', $expense->amount);
        $this->assertSame($category->id, $expense->category_id);
        $this->assertSame(1, $plan->refresh()->completed_occurrences);
    }

    public function test_recording_rejects_invalid_amounts_future_dates_and_incompatible_categories(): void
    {
        $plan = $this->user->plannedPayments()->create(['name' => 'Renewal', 'amount' => '12.50', 'frequency' => 'once', 'first_due_on' => '2026-12-17']);
        $foreign = Category::factory()->for(User::factory())->expense()->create();
        $income = Category::factory()->for($this->user)->income()->create();

        $form = Livewire::test(UpcomingPayments::class)->call('openRecord', $plan->id, '2026-12-17')
            ->assertDispatched('open-record-payment')->assertSet('recordingName', 'Renewal')
            ->set('paidOn', '2026-12-18')->set('paidCategory', $foreign->id)->set('paidAmount', '0')
            ->call('recordPayment')->assertHasErrors(['paidOn' => 'before_or_equal', 'paidCategory' => 'exists', 'paidAmount' => 'gt'])
            ->set('paidOn', '2026-12-16')->set('paidCategory', $income->id)->set('paidAmount', '0.123')
            ->call('recordPayment')->assertHasErrors(['paidAmount' => 'regex', 'paidCategory' => 'exists'])
            ->set('paidCategory', null)->set('paidAmount', '10000000000')->call('recordPayment')->assertHasErrors(['paidAmount' => 'max'])
            ->set('paidAmount', '')->set('paidOn', '')->call('recordPayment')->assertHasErrors(['paidAmount' => 'required', 'paidOn' => 'required']);
        $this->assertDatabaseCount('transactions', 0);
        $form->call('openRecord', $plan->id, '2026-12-17')->assertHasNoErrors()
            ->call('recordPayment')->assertDispatched('close-record-payment')->assertSet('recordingId', null)
            ->assertSee('Payment marked done and transaction recorded.');
        $this->assertNull(Transaction::sole()->category_id);
        $form->call('openRecord', $plan->id, '2026-12-17')->assertNotDispatched('open-record-payment')->assertSee('Renewal has already been completed.');
    }

    public function test_a_snapshot_requires_a_balance_and_preserves_an_incomplete_inline_row(): void
    {
        Livewire::test(NetWorthTracker::class)->call('openModal')->call('save')->assertHasErrors('save')
            ->assertSee('Add at least one asset or liability before saving.')
            ->set('newAssetAmount', '125')->call('save')->assertHasErrors('newAssetCategory')
            ->assertSet('newAssetAmount', '125')->set('newAssetCategory', 'Bank')
            ->set('newLiabilityAmount', '75')->call('save')->assertHasErrors('newLiabilityCategory')
            ->set('newLiabilityCategory', 'Card')->call('save')->assertHasNoErrors();
        $this->assertSame('50.00', NetWorthEntry::sole()->net_worth);
    }

    public function test_a_matching_import_keeps_decisions_for_category_edits_but_rechecks_amounts_and_directions(): void
    {
        $this->expense('2026-12-10', 'Book shop', 12);
        $this->expense('2026-12-10', 'Book shop', 10);
        $this->expense('2026-12-10', 'Book shop', 10)->update(['type' => 'income']);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $category = Category::factory()->for($this->user)->expense()->create();
        $row = $this->stage($import, ' BOOK   SHOP ', -12);
        $review = Livewire::test(StatementImportReview::class, ['importId' => $import->id]);
        $review->assertViewHas('unresolved', 1);
        $review->call('resolveMatch', $row->id, false)
            ->call('editTransaction', $row->id)->set('editForm.category_id', $category->id)
            ->call('updateTransaction')->assertHasNoErrors()->call('updateType', $row->id, 'expense')
            ->assertViewHas('unresolved', 0)->assertViewHas('summary', fn ($s): bool => $s['included_matches'] === 1);
        $this->assertSame($category->id, $row->refresh()->category_id);
        $review->call('editTransaction', $row->id)->set('editForm.amount', '10')->call('updateTransaction')
            ->assertHasNoErrors()->assertSet('ledgerDecisions', [])->assertViewHas('unresolved', 1);
        $review->call('resolveMatch', $row->id, false)->call('updateType', $row->id, 'income')
            ->assertSet('ledgerDecisions', [])->assertViewHas('unresolved', 1);
        $this->assertNull($row->refresh()->category_id);
    }

    public function test_invalid_occurrences_cannot_overwrite_a_series_or_recreate_a_removed_payment(): void
    {
        $series = $this->expense('2026-11-10', 'Rent', 700, 'monthly');
        $ledger = Livewire::test(TransactionManager::class)->call('viewSavedEntry')->assertNotDispatched('reveal-saved-entry')
            ->call('setPage', 3)->set('scope', 'all')->assertSet('paginators.page', 1)->assertSet('searchScope', 'history')->call('showSelectedMonth')->assertSet('searchScope', 'month')
            ->set('search', '12345678901')->assertDontSee('Rent')->call('clearSearch')
            ->call('edit', $series->id, 'bad date')->assertHasErrors('save')->assertNotDispatched('open-transaction-modal')
            ->call('edit', $series->id, '2026-12-10')->set('is_recurring', true)->assertSet('is_recurring', false)
            ->set('editScope', 'future')->set('is_recurring', false)->assertSet('is_recurring', true)->assertSet('frequency', 'monthly')
            ->set('editScope', 'invalid')->call('save')->assertHasErrors('save')
            ->set('editScope', 'only')->assertHasNoErrors()->set('amount', '650');
        $series->occurrenceExceptions()->create(['date' => '2026-12-10']);
        $ledger->call('save')->assertHasErrors('save')->assertNotDispatched('close-transaction-modal');
        $this->assertSame('700.00', $series->refresh()->amount);
        $series->delete();
        $ledger->call('save')->assertHasErrors('save');
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_changing_the_day_after_a_short_month_split_reanchors_the_schedule(): void
    {
        $series = $this->expense('2026-02-28', 'Rent', 700, 'monthly');
        $series->update(['recurrence_day' => 31]);
        $form = Livewire::test(TransactionManager::class)->call('edit', $series->id)
            ->assertSee('31 Mar 2026')->set('amount', '720')->call('save')->assertHasNoErrors();
        $this->assertSame(31, $series->refresh()->recurrence_day);
        $form->call('edit', $series->id)->set('date', '2026-02-26')->assertSee('26 Mar 2026')
            ->call('save')->assertHasNoErrors();
        $this->assertNull($series->refresh()->recurrence_day);
        $this->assertSame(26, $series->projectOccurrencesForMonth(3, 2026)->sole()->date->day);
    }

    public function test_snapshot_collision_during_save_preserves_the_draft_and_exposes_the_new_entry(): void
    {
        $form = Livewire::test(NetWorthTracker::class)->call('openModal')
            ->set('newAssetCategory', 'Cash')->set('newAssetAmount', '150');
        // The competing snapshot arrives after the initial availability check but before the write.
        $inserted = false;
        DB::listen(function ($query) use (&$inserted): void {
            if (!$inserted && str_contains($query->sql, 'net_worth_entries') && str_contains($query->sql, 'limit 1')) {
                $inserted = true;
                NetWorthEntry::factory()->for($this->user)->create(['date' => '2026-12-17']);
            }
        });
        $form->call('save')->assertHasErrors('save')->assertNotDispatched('close-networth-modal')
            ->assertSet('conflictingEntryId', NetWorthEntry::sole()->id)->assertSet('assetLines.0.category', 'Cash');
    }

    public function test_snapshot_save_does_not_hide_unrelated_constraint_failures(): void
    {
        $form = Livewire::test(NetWorthTracker::class)->call('openModal')->set('newAssetCategory', 'Cash')->set('newAssetAmount', '150');
        NetWorthEntry::creating(static function (): never {
            throw new UniqueConstraintViolationException('testing', 'insert', [], new RuntimeException('Unrelated constraint'));
        });

        $this->expectException(UniqueConstraintViolationException::class);
        $form->call('save');
    }

    public function test_first_budget_category_is_validated_scoped_and_cleared_when_the_dialog_closes(): void
    {
        Category::factory()->for(User::factory())->expense()->create(['name' => 'Travel']);
        $form = Livewire::test(BudgetManager::class)->call('openModal')->set('amount', '80')
            ->set('newCategoryTreatment', '')->call('createCategory')
            ->assertHasErrors(['newCategoryName' => 'required', 'newCategoryTreatment' => 'required'])
            ->assertSee('The category name field is required.')
            ->set('newCategoryName', str_repeat('a', 256))->set('newCategoryTreatment', 'saving')
            ->call('createCategory')->assertHasErrors(['newCategoryName' => 'max', 'newCategoryTreatment' => 'in'])
            ->set('newCategoryName', '  Travel  ')->set('newCategoryTreatment', 'spending')
            ->call('createCategory')->assertHasNoErrors()->assertSet('newCategoryName', 'Travel');
        $this->assertSame('Travel', $this->user->categories()->sole()->name);
        $form->call('createCategory')->assertHasErrors(['newCategoryName' => 'unique'])
            ->set('newCategoryTreatment', 'investment')->call('resetForm')
            ->assertSet('newCategoryName', '')->assertSet('newCategoryTreatment', 'spending')
            ->call('save')->assertHasErrors('category_id')->assertSee('Choose a category for this budget.');
    }

    public function test_history_dates_and_signed_search_distinguish_amounts_from_long_references(): void
    {
        $this->user->setSelectedPeriod(11, 2026);
        $ref = $this->expense('2026-11-02', 'Ref +12345678901', 10);
        $this->expense('2026-11-03', 'Large entry', 1234567890);
        Livewire::test(TransactionManager::class)->set('searchScope', 'history')->set('search', '   ')
            ->call('openModal')->assertSet('date', '2026-11-01')
            ->set('search', 'Ref')->call('openModal')->assertSet('date', '2026-12-17')
            ->set('searchScope', 'month')->set('search', '+12345678901')->assertSee('Ref +12345678901')
            ->set('search', '-1234567890')->assertSee('Large entry')->assertDontSee('Ref +12345678901')
            ->call('edit', $ref->id)->assertSet('is_recurring', false)
            ->set('date', '')->call('save')->assertHasErrors(['date' => 'required'])
            ->set('editScope', 'series')->assertSet('date', '');
    }

    public function test_future_changes_never_move_before_the_split_and_can_start_on_the_first_payment(): void
    {
        $series = $this->expense('2026-01-31', 'Rent', 700, 'monthly');
        $form = Livewire::test(TransactionManager::class)->call('edit', $series->id, '2026-02-28')
            ->set('editScope', 'future')->set('date', '2026-02-27')->call('save')
            ->assertHasErrors(['date' => 'after_or_equal'])->set('editScope', 'series')
            ->assertHasNoErrors()->assertSet('date', '2026-01-31')->set('amount', '710')->call('save')->assertHasNoErrors();
        $this->assertSame('710.00', Transaction::sole()->amount);
        $form->call('edit', $series->id, '2026-01-31')->set('editScope', 'future')
            ->set('amount', '720')->call('save')->assertHasNoErrors();
        $this->assertSame('720.00', Transaction::sole()->amount);
        $form->call('edit', $series->id, '2026-02-28')->set('editScope', 'future')
            ->set('frequency', 'quarterly')->assertSee('28 May 2026')->call('save')->assertHasNoErrors();
        $this->assertNull(Transaction::whereKeyNot($series->id)->sole()->recurrence_day);
    }

    public function test_repeated_splits_preserve_the_original_anchor_in_short_months_and_leap_years(): void
    {
        $rent = $this->expense('2026-02-28', 'Rent', 500, 'monthly');
        $rent->update(['recurrence_day' => 31]);
        Livewire::test(TransactionManager::class)->call('edit', $rent->id, '2026-04-30')
            ->set('editScope', 'future')->assertSee('31 May 2026')->call('save')->assertHasNoErrors();
        $new = Transaction::whereKeyNot($rent->id)->sole();
        $this->assertSame(31, $new->recurrence_day);
        $leap = $this->expense('2024-02-29', 'Holiday', 55, 'yearly');
        Livewire::test(TransactionManager::class)->call('edit', $leap->id, '2026-02-28')
            ->set('editScope', 'future')->assertSee('29 Feb 2028')->call('save')->assertHasNoErrors();
        $this->assertSame(29, Transaction::where('description', 'Holiday')->whereKeyNot($leap->id)->sole()
            ->projectOccurrencesForMonth(2, 2028)->sole()->date->day);
    }

    public function test_replacing_a_single_occurrence_explicitly_removes_recurrence_attributes(): void
    {
        $rent = $this->expense('2026-01-15', 'Rent', 500, 'monthly');
        $data = ['user_id' => $this->user->id, 'type' => 'expense', 'description' => 'Adjusted rent', 'amount' => 570,
            'date' => '2026-02-15', 'is_recurring' => true, 'frequency' => 'monthly', 'recurring_until' => '2026-05-15'];
        $replacement = TransactionEditor::save($rent->id, '2026-02-15', 'only', $data);
        $this->assertInstanceOf(Transaction::class, $replacement);
        $this->assertFalse($replacement->is_recurring);
        $this->assertNull($replacement->frequency);
        $this->assertNull($replacement->recurring_until);
        $this->assertNull(TransactionEditor::save($replacement->id, '2026-02-15', 'only', $data));
        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_ledger_match_fingerprints_bind_a_charge_to_its_amount_date_description_and_record(): void
    {
        $income = $this->expense('2026-12-10', 'Fee refund', 7.85);
        $income->update(['type' => 'income']);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $other = $this->stage($import, 'UNRELATED', -15);
        $first = $this->stage($import, 'FEE REFUND', 7.85);
        $second = $this->stage($import, 'FEE REFUND', 7.85);
        $token = $income->id . '-' . hash('sha256', '2026-12-10|785|FEE REFUND');
        $match = ['token' => $token, 'recurring' => false];
        $matches = new DuplicateDetector($this->user->id)->ledgerMatches($import->importedTransactions()->get());
        $this->assertSame($match, $matches[$first->id]);
        $this->assertSame($match, $matches[$second->id]);
        $this->assertArrayNotHasKey($other->id, $matches);
        $other->update(['date' => '2026-12-11']);
        $review = Livewire::test(StatementImportReview::class, ['importId' => $import->id]);
        $review->assertViewHas('unresolved', 2)
            ->assertViewHas('summary', fn ($s): bool => $s['possible_duplicates'] === 2 && $s['included_matches'] === 2);
        $review->call('resolveMatch', $first->id, true)->call('resolveMatch', $second->id, true)
            ->assertViewHas('summary', fn ($s): bool => $s['new_transactions'] === 1 && $s['included_matches'] === 0);
    }

    public function test_commit_rejects_a_replaced_ledger_charge_even_if_the_row_id_is_unchanged(): void
    {
        Storage::fake(BankStatementConfig::statementsDisk());
        $this->expense('2026-12-10', 'Lunch', 10);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $row = $this->stage($import, 'LUNCH', -10);
        $committer = new StatementImportCommitter($import);
        $this->assertFalse($committer->commit());
        $this->assertFalse($committer->commit([$row->id => ['token' => 'previous decision', 'skip' => true]]));
        $this->assertFalse($row->refresh()->is_duplicate);
        $this->assertFalse($row->is_committed);
        $this->assertTrue($import->refresh()->isParsed());
    }

    public function test_an_unchanged_import_does_not_reclassify_a_row_when_a_prior_file_has_the_same_hash(): void
    {
        $first = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $this->stage($first, 'TRAVEL', -25);
        $import = BankStatementImport::factory()->for($this->user)->parsed()->create();
        $entry = $this->stage($import, 'TRAVEL', -25);
        Livewire::test(StatementImportReview::class, ['importId' => $import->id])
            ->call('editTransaction', $entry->id)->call('updateTransaction')->assertHasNoErrors();
        $this->assertFalse($entry->refresh()->is_duplicate);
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
