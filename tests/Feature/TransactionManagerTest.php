<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Transactions\TransactionManager;
use App\Models\BankProfile;
use App\Models\BankStatementImport;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class TransactionManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_quick_add_opens_the_standard_form_without_recent_entries(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create(['description' => 'Groceries', 'amount' => 21.50, 'type' => 'expense']);

        Livewire::actingAs($user);
        Livewire::withQueryParams(['new' => 1])->test(TransactionManager::class)
            ->assertDispatched('open-transaction-modal')
            ->assertDontSee('Use a recent entry')
            ->assertSet('description', null)
            ->assertSet('amount', '');
    }

    public function test_import_filter_shows_only_transactions_from_own_statement(): void
    {
        $user = User::factory()->create();
        $profile = BankProfile::factory()->for($user)->create();
        $import = BankStatementImport::factory()->for($user)->for($profile, 'bankProfile')->create();
        $other = User::factory()->create();
        $otherProfile = BankProfile::factory()->for($other)->create();
        $otherImport = BankStatementImport::factory()->for($other)->for($otherProfile, 'bankProfile')->create();
        Transaction::factory()->for($user)->create(['description' => 'From statement', 'source_import_id' => $import->id]);
        Transaction::factory()->for($user)->create(['description' => 'Other entry']);

        Livewire::actingAs($user);
        Livewire::withQueryParams(['import' => $import->id, 'scope' => 'all'])->test(TransactionManager::class)
            ->assertViewHas('transactions', fn ($rows): bool => $rows->total() === 1 && $rows->first()->description === 'From statement');
        Livewire::withQueryParams(['import' => $otherImport->id, 'scope' => 'all'])->test(TransactionManager::class)
            ->assertSet('filterImportId', null);
    }

    public function test_recurring_form_previews_dates_using_the_anchored_schedule(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(TransactionManager::class)
            ->set('date', '2024-01-31')
            ->set('is_recurring', true)
            ->set('frequency', 'monthly')
            ->assertSee('31 Jan 2024')
            ->assertSee('29 Feb 2024')
            ->assertSee('31 Mar 2024')
            ->assertDontSee('30 Apr 2024')
            ->set('recurring_until', '2024-02-15')
            ->assertSee('31 Jan 2024')
            ->assertDontSee('29 Feb 2024');
    }

    public function test_recurring_preview_handles_leap_day_and_invalid_dates(): void
    {
        $user = User::factory()->create();
        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $component = $testable->instance();
        $this->assertInstanceOf(TransactionManager::class, $component);
        $component->is_recurring = true;
        $component->frequency = 'yearly';
        $component->date = '2024-02-29';

        $this->assertSame(['29 Feb 2024', '28 Feb 2025', '28 Feb 2026'], $component->recurringPreview());

        $component->date = 'not-a-date';
        $this->assertCount(0, $component->recurringPreview());
    }

    public function test_recurring_preview_requires_a_valid_schedule_and_shows_exactly_three_weekly_dates(): void
    {
        $user = User::factory()->create();
        $component = Livewire::actingAs($user)->test(TransactionManager::class)->instance();
        $this->assertInstanceOf(TransactionManager::class, $component);
        $component->date = '2024-05-01';
        $component->frequency = 'weekly';

        $this->assertCount(0, $component->recurringPreview());

        $component->is_recurring = true;
        $component->date = '   ';
        $this->assertCount(0, $component->recurringPreview());

        $component->date = '2024-05-01';
        $component->frequency = 'daily';
        $this->assertCount(0, $component->recurringPreview());

        $component->frequency = 'weekly';
        $this->assertSame(['1 May 2024', '8 May 2024', '15 May 2024'], $component->recurringPreview());
    }

    public function test_monthly_preview_includes_the_third_month(): void
    {
        $user = User::factory()->create();
        $component = Livewire::actingAs($user)->test(TransactionManager::class)->instance();
        $this->assertInstanceOf(TransactionManager::class, $component);
        $component->date = '2024-01-15';
        $component->is_recurring = true;
        $component->frequency = 'monthly';

        $this->assertSame(['15 Jan 2024', '15 Feb 2024', '15 Mar 2024'], $component->recurringPreview());
    }

    public function test_mount_sets_date_month_and_year_to_current(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('date', '2024-06-15')
            ->assertSet('periodMonth', 6)
            ->assertSet('periodYear', 2024);
    }

    public function test_mount_uses_the_users_persisted_period(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create(['selected_month' => 3, 'selected_year' => 2023]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('periodMonth', 3)
            ->assertSet('periodYear', 2023)
            ->assertSet('date', '2023-03-01');
    }

    public function test_new_transaction_date_defaults_to_today_for_the_current_month(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('openModal')
            ->assertSet('date', '2024-06-15');
    }

    public function test_new_transaction_date_defaults_to_first_of_a_past_month(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create(['selected_month' => 2, 'selected_year' => 2024]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('openModal')
            ->assertSet('date', '2024-02-01');
    }

    public function test_period_changed_event_updates_the_transaction_period(): void
    {
        $user = User::factory()->create(['selected_month' => 5, 'selected_year' => 2024]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->dispatch('period-changed', month: 1, year: 2020)
            ->assertSet('periodMonth', 1)
            ->assertSet('periodYear', 2020);
    }

    public function test_save_creates_non_recurring_transaction_with_null_frequency(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('description', 'Coffee')
            ->set('is_recurring', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('status', 'Transaction saved successfully.')
            ->call('resetForm')
            ->assertSee('View saved entry')
            ->set('search', 'Coffee')
            ->assertSet('status', '')
            ->assertSet('savedDate', null)
            ->assertSet('savedTransactionId', null)->assertSet('previousView', [])
            ->assertDontSee('View saved entry')
            ->set('search', '')
            ->assertDontSee('Transaction saved successfully.')
            ->call('viewSavedEntry')->assertNotDispatched('reveal-saved-entry');

        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => Transaction::TYPE_EXPENSE,
            'description' => 'Coffee',
            'is_recurring' => false,
            'frequency' => null,
            'recurring_until' => null,
        ]);
    }

    public function test_return_from_saved_entry_restores_the_filtered_ledger_and_page(): void
    {
        $user = User::factory()->create(['selected_month' => 5, 'selected_year' => 2025]);
        $import = BankStatementImport::factory()->for($user)->create();
        $parent = Category::factory()->for($user)->expense()->create();
        $child = Category::factory()->subcategoryOf($parent)->create();
        Transaction::factory()->for($user)->for($child)->count(21)->create([
            'date' => '2025-05-02', 'description' => 'Train', 'type' => 'expense', 'source_import_id' => $import->id,
        ]);
        $view = [
            'periodMonth' => 5, 'periodYear' => 2025, 'search' => 'Train', 'searchScope' => 'history', 'scope' => 'all',
            'filterParentCategory' => $parent->id, 'filterSubCategory' => $child->id, 'filterType' => 'expense',
            'filterImportId' => $import->id, 'paginators.page' => 2,
        ];

        $ledger = Livewire::actingAs($user)->test(TransactionManager::class)
            ->set('scope', 'all')->set('search', 'Train')->set('filterType', 'expense')
            ->set('filterParentCategory', $parent->id)->set('filterSubCategory', $child->id)
            ->set('filterImportId', $import->id)->call('nextPage')
            ->call('openModal')->set('date', '2026-03-17')->set('amount', '15')->call('save')
            ->assertHasNoErrors()->assertSet('previousView', $view)->assertDontSee('Back to previous results')
            ->call('viewSavedEntry')->assertSee('Back to previous results')->call('returnToResults');
        foreach ($view as $field => $value) {
            $ledger->assertSet($field, $value);
        }

        $ledger->assertViewHas('transactions', fn ($rows): bool => $rows->count() === 1 && $rows->first()->description === 'Train');
        $this->assertSame(2025, $user->refresh()->selected_year);
    }

    public function test_revealing_an_entry_in_the_same_view_does_not_offer_a_redundant_return(): void
    {
        Livewire::actingAs(User::factory()->create())->test(TransactionManager::class)
            ->set('amount', '8')->call('save')->call('viewSavedEntry')
            ->assertSeeHtml('data-saved-row')->assertDontSee('Back to previous results')->assertSet('previousView', []);
    }

    public function test_ledger_navigation_retires_feedback_even_when_already_on_the_first_page(): void
    {
        $ledger = Livewire::actingAs(User::factory()->create())->test(TransactionManager::class);
        $ledger->set('amount', '10')->call('save')->assertSee('View saved entry')
            ->set('filterType', 'income')->assertDontSeeHtml('data-action-feedback')
            ->set('amount', '20')->call('save')->assertSee('View saved entry')
            ->call('clearFilters')->assertDontSeeHtml('data-action-feedback')
            ->set('amount', '30')->call('save')->assertSee('View saved entry')
            ->set('searchScope', 'history')->assertDontSeeHtml('data-action-feedback')
            ->set('amount', '40')->call('save')->assertSee('View saved entry')
            ->dispatch('period-changed', month: 5, year: 2024)->assertDontSeeHtml('data-action-feedback')
            ->set('scope', 'all')->set('amount', '50')->call('save')->assertSee('View saved entry')
            ->call('nextPage')->assertDontSeeHtml('data-action-feedback');
    }

    #[TestWith(['openModal'])]
    #[TestWith(['edit'])]
    #[TestWith(['confirmDelete'])]
    #[TestWith(['save'])]
    public function test_starting_a_new_action_clears_the_previous_saved_entry(string $action): void
    {
        $ledger = Livewire::actingAs(User::factory()->create())->test(TransactionManager::class)
            ->set('amount', '10')->call('save')->assertSee('View saved entry');
        $arguments = in_array($action, ['edit', 'confirmDelete'], true) ? [Transaction::sole()->id] : [];

        $ledger->call($action, ...$arguments)
            ->assertSet('status', '')->assertSet('savedDate', null)->assertSet('savedTransactionId', null)
            ->assertDontSeeHtml('data-action-feedback');
    }

    public function test_save_creates_recurring_monthly_transaction(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_INCOME)
            ->set('amount', '1500.00')
            ->set('date', '2024-06-01')
            ->set('is_recurring', true)
            ->set('frequency', 'monthly')
            ->set('recurring_until', '2025-06-01')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => Transaction::TYPE_INCOME,
            'is_recurring' => true,
            'frequency' => 'monthly',
        ]);
    }

    public function test_save_updates_existing_transaction(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '100.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('transactionId', $transaction->id)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '200.00')
            ->set('date', '2024-06-10')
            ->set('is_recurring', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'amount' => '200.00',
        ]);
    }

    public function test_save_adds_error_when_transaction_id_not_found(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('transactionId', 99999)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->call('save')
            ->assertHasErrors('save');
    }

    public function test_save_cannot_update_another_users_transaction(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherTransaction = Transaction::factory()->for($otherUser)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '100.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('transactionId', $otherTransaction->id)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->call('save')
            ->assertHasErrors('save');

        // Original amount must remain unchanged
        $this->assertDatabaseHas('transactions', [
            'id' => $otherTransaction->id,
            'amount' => '100.00',
        ]);
    }

    public function test_save_fails_validation_with_invalid_type(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', 'invalid')
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->call('save')
            ->assertHasErrors(['type']);
    }

    public function test_save_fails_validation_with_amount_below_minimum(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '0.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->call('save')
            ->assertHasErrors(['amount']);
    }

    public function test_save_fails_validation_when_frequency_missing_and_is_recurring_true(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', true)
            ->set('frequency')
            ->call('save')
            ->assertHasErrors(['frequency']);
    }

    public function test_save_fails_validation_when_category_belongs_to_different_user(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherCategory = Category::factory()->for($otherUser)->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->set('category_id', $otherCategory->id)
            ->call('save')
            ->assertHasErrors(['category_id']);
    }

    public function test_edit_loads_all_fields_from_existing_transaction(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->income()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => $category->id,
            'type' => Transaction::TYPE_INCOME,
            'amount' => '250.00',
            'date' => '2024-06-15',
            'description' => 'Freelance payment',
            'is_recurring' => true,
            'frequency' => 'monthly',
            'recurring_until' => '2024-12-31',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('edit', $transaction->id)
            ->assertSet('transactionId', $transaction->id)
            ->assertSet('type', Transaction::TYPE_INCOME)
            ->assertSet('amount', '250.00')
            ->assertSet('date', '2024-06-15')
            ->assertSet('description', 'Freelance payment')
            ->assertSet('category_id', $category->id)
            ->assertSet('is_recurring', true)
            ->assertSet('frequency', 'monthly')
            ->assertSet('recurring_until', '2024-12-31');
    }

    public function test_edit_returns_404_for_another_users_transaction(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherTransaction = Transaction::factory()->for($otherUser)->create([
            'category_id' => null,
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('edit', $otherTransaction->id)
            ->assertStatus(404);
    }

    public function test_delete_removes_non_recurring_transaction(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $transaction->id, '2024-06-01')
            ->assertDispatched('open-delete-transaction-modal')
            ->call('delete')
            ->assertDispatched('close-delete-transaction-modal')
            ->assertHasNoErrors()
            ->assertSee('Transaction removed.')
            ->assertDontSee('View saved entry')
            ->set('scope', 'all')->assertDontSee('Transaction removed.');

        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
    }

    public function test_delete_without_a_confirmed_transaction_does_nothing(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('delete')
            ->assertSet('deletingTransactionId', null)
            ->assertNotDispatched('close-delete-transaction-modal');

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
    }

    public function test_delete_confirmation_uses_description_and_fallback_label(): void
    {
        $user = User::factory()->create();
        $described = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'description' => 'Groceries',
            'is_recurring' => false,
            'frequency' => null,
        ]);
        $unnamed = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'description' => '',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $described->id)
            ->assertSet('deletingDescription', 'Groceries')
            ->call('confirmDelete', $unnamed->id)
            ->assertSet('deletingDescription', 'this transaction');
    }

    public function test_delete_removes_entire_recurring_series_when_no_occurrence_date(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'is_recurring' => true,
            'frequency' => 'monthly',
            'date' => '2024-06-01',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $transaction->id, '2024-06-01')
            ->call('delete', true)
            ->assertHasNoErrors()
            ->assertSee('Recurring transaction series removed.')
            ->assertSet('deletingTransactionId', null)
            ->assertSet('deletingOccurrenceDate', null)
            ->assertSet('deletingDescription', '')
            ->assertSet('deletingIsRecurring', false)
            ->assertDispatched('close-delete-transaction-modal');

        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
    }

    public function test_delete_creates_occurrence_exception_for_recurring_transaction(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'is_recurring' => true,
            'frequency' => 'monthly',
            'date' => '2024-05-01',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $transaction->id, '2024-06-01')
            ->call('delete')
            ->assertHasNoErrors()
            ->assertSee('Transaction occurrence removed.')
            ->assertSet('deletingTransactionId', null)
            ->assertSet('deletingOccurrenceDate', null)
            ->assertSet('deletingDescription', '')
            ->assertSet('deletingIsRecurring', false)
            ->assertDispatched('close-delete-transaction-modal');

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
        $this->assertDatabaseHas('transaction_exceptions', [
            'transaction_id' => $transaction->id,
            'date' => Carbon::parse('2024-06-01')->toDateTimeString(),
        ]);
    }

    public function test_delete_requires_a_date_for_a_recurring_occurrence(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'is_recurring' => true,
            'frequency' => 'monthly',
            'date' => '2024-05-01',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $transaction->id)
            ->call('delete')
            ->assertHasErrors(['delete' => 'An occurrence date is required.'])
            ->assertSet('deletingTransactionId', $transaction->id)
            ->assertNotDispatched('close-delete-transaction-modal');

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
        $this->assertDatabaseCount('transaction_exceptions', 0);
    }

    public function test_delete_returns_error_for_invalid_occurrence_date_format(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'is_recurring' => true,
            'frequency' => 'monthly',
            'date' => '2024-05-01',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $transaction->id, 'not-a-date')
            ->call('delete', false)
            ->assertHasErrors('delete');

        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
        $this->assertDatabaseCount('transaction_exceptions', 0);
    }

    public function test_delete_returns_404_for_another_users_transaction(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherTransaction = Transaction::factory()->for($otherUser)->create([
            'category_id' => null,
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('confirmDelete', $otherTransaction->id)
            ->assertStatus(404);

        $this->assertDatabaseHas('transactions', ['id' => $otherTransaction->id]);
    }

    public function test_updated_is_recurring_false_clears_frequency_and_recurring_until(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            // Bootstrap a recurring state first
            ->set('is_recurring', true)
            ->set('frequency', 'monthly')
            ->set('recurring_until', '2025-01-01')
            // Toggle off
            ->set('is_recurring', false)
            ->assertSet('frequency', null)
            ->assertSet('recurring_until', null);
    }

    public function test_updated_is_recurring_true_defaults_frequency_to_monthly_when_not_set(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('frequency')
            ->set('is_recurring', true)
            ->assertSet('frequency', 'monthly');
    }

    public function test_updated_is_recurring_true_does_not_override_existing_frequency(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('frequency', 'weekly')
            ->set('is_recurring', true)
            ->assertSet('frequency', 'weekly');
    }

    public function test_render_filter_type_shows_only_income_transactions(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_INCOME,
            'amount' => '1000.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '50.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterType', Transaction::TYPE_INCOME)
            ->assertViewHas('transactions', fn ($transactions): bool => $transactions->count() === 1
                && $transactions->every(fn ($t): bool => $t->type === Transaction::TYPE_INCOME));
    }

    public function test_render_filter_category_shows_only_matching_category_transactions(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();

        Transaction::factory()->for($user)->create([
            'category_id' => $category->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '30.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '20.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterParentCategory', $category->id)
            ->assertViewHas('transactions', fn ($transactions): bool => $transactions->count() === 1
                && $transactions->every(fn ($t): bool => $t->category_id === $category->id));
    }

    public function test_uncategorised_filter_matches_the_dashboard_and_works_in_history_and_search(): void
    {
        Carbon::setTestNow('2026-12-16');
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        $user->transactions()->createMany([
            ['type' => 'income', 'date' => '2026-11-10', 'description' => 'Regular deposit', 'amount' => 10, 'is_recurring' => true, 'frequency' => 'monthly'],
            ['type' => 'expense', 'date' => '2026-12-21', 'description' => 'Scheduled expense', 'amount' => 7],
            ['type' => 'expense', 'date' => '2026-12-12', 'description' => 'Regular bill', 'amount' => 1, 'category_id' => $category->id],
        ]);

        Livewire::withQueryParams(['category' => Transaction::FILTER_UNCATEGORISED])
            ->actingAs($user)->test(TransactionManager::class)
            ->assertSet('filterParentCategory', Transaction::FILTER_UNCATEGORISED)
            ->assertSee('Regular deposit')->assertSee('Scheduled expense')->assertDontSee('Regular bill')
            ->set('filterType', Transaction::TYPE_EXPENSE)
            ->assertSee('Scheduled expense')->assertDontSee('Regular deposit')
            ->set('filterType', null)->set('scope', 'all')
            ->assertViewHas('transactions', fn ($rows): bool => $rows->total() === 2)
            ->set('search', 'Regular')
            ->assertViewHas('transactions', fn ($rows): bool => $rows->total() === 2)
            ->assertSee('Regular deposit')->assertDontSee('Regular bill')
            ->call('clearFilters')
            ->assertSee('Regular bill')
            ->set('filterParentCategory', Transaction::FILTER_UNCATEGORISED)
            ->set('filterParentCategory', $category->id)
            ->assertSee('Regular bill')->assertDontSee('Regular deposit');
    }

    public function test_query_parameters_initialise_transaction_filters(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);

        Livewire::withQueryParams([
            'category' => $parent->id,
            'subcategory' => $sub->id,
            'type' => Transaction::TYPE_EXPENSE,
        ])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('filterParentCategory', $parent->id)
            ->assertSet('filterSubCategory', $sub->id)
            ->assertSet('filterType', Transaction::TYPE_EXPENSE);
    }

    public function test_category_and_type_query_parameters_filter_transactions(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        $other = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);
        $income = Category::factory()->for($user)->income()->create(['name' => 'Salary']);

        Transaction::factory()->for($user)->create([
            'category_id' => $parent->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '25.00',
            'date' => '2024-06-08',
            'is_recurring' => false,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $sub->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '50.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $other->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '100.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $income->id,
            'type' => Transaction::TYPE_INCOME,
            'amount' => '200.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);

        Livewire::withQueryParams([
            'category' => $parent->id,
            'type' => Transaction::TYPE_EXPENSE,
        ])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertViewHas('transactions', fn ($transactions): bool => $transactions->count() === 2
                && $transactions->every(fn ($transaction): bool => $transaction->type === Transaction::TYPE_EXPENSE)
                && $transactions->pluck('category_id')->sort()->values()->all() === [$parent->id, $sub->id]);
    }

    public function test_render_filter_by_parent_category_includes_subcategory_transactions(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        $other = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);

        Transaction::factory()->for($user)->create([
            'category_id' => $sub->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '50.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $other->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '100.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);

        // Selecting the parent shows transactions from all its subcategories.
        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterParentCategory', $parent->id)
            ->assertViewHas('transactions', fn ($transactions): bool => $transactions->count() === 1
                && $transactions->every(fn ($t): bool => $t->category_id === $sub->id));
    }

    public function test_render_filter_sub_category_drills_down_within_parent(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub1 = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        $sub2 = Category::factory()->subcategoryOf($parent)->create(['name' => 'Restaurants']);

        Transaction::factory()->for($user)->create([
            'category_id' => $sub1->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '50.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $sub2->id,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '30.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
        ]);

        // Selecting parent shows both subcategory transactions.
        $testable = Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterParentCategory', $parent->id);

        $testable->assertViewHas('transactions', fn ($t): bool => $t->count() === 2);

        // Drilling into sub1 narrows to just that subcategory.
        $testable
            ->set('filterSubCategory', $sub1->id)
            ->assertViewHas('transactions', fn ($transactions): bool => $transactions->count() === 1
                && $transactions->every(fn ($t): bool => $t->category_id === $sub1->id));
    }

    public function test_selected_parent_supplies_its_children_to_the_subcategory_filter(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $child = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        $otherParent = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
        Category::factory()->subcategoryOf($otherParent)->create(['name' => 'Rail']);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterParentCategory', $parent->id)
            ->assertViewHas('filterSubCategories', fn ($categories): bool => $categories->pluck('id')->all() === [$child->id]);
    }

    public function test_updated_filter_parent_category_resets_sub_category(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterParentCategory', $parent->id)
            ->set('filterSubCategory', $sub->id)
            ->assertSet('filterSubCategory', $sub->id)
            ->set('filterParentCategory')
            ->assertSet('filterSubCategory', null);
    }

    public function test_reset_form_restores_all_fields_to_defaults(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('new', true)
            ->set('transactionId', 999)
            ->set('type', Transaction::TYPE_INCOME)
            ->set('amount', '500.00')
            ->set('description', 'Some description')
            ->set('is_recurring', true)
            ->set('frequency', 'weekly')
            ->set('recurring_until', '2025-12-31')
            ->call('resetForm')
            ->assertSet('new', false)
            ->assertSet('transactionId', null)
            ->assertSet('type', Transaction::TYPE_EXPENSE)
            ->assertSet('amount', '')
            ->assertSet('description', null)
            ->assertSet('category_id', null)
            ->assertSet('is_recurring', false)
            ->assertSet('frequency', null)
            ->assertSet('recurring_until', null);
    }

    public function test_subclass_can_extend_transaction_validation_rules(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(TransactionManagerWithHigherMinimum::class)
            ->set('amount', '50.00')->set('date', '2026-10-04')
            ->call('save')->assertHasErrors(['amount' => 'min']);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_open_modal_dispatches_open_transaction_modal_event(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('openModal')
            ->assertDispatched('open-transaction-modal');
    }

    public function test_open_modal_resets_form_state(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_INCOME,
            'amount' => '300.00',
            'date' => '2024-06-15',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('edit', $transaction->id)
            ->assertSet('transactionId', $transaction->id)
            ->call('openModal')
            ->assertSet('transactionId', null)
            ->assertSet('type', Transaction::TYPE_EXPENSE)
            ->assertSet('amount', '');
    }

    public function test_edit_dispatches_open_transaction_modal_event(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '50.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->call('edit', $transaction->id)
            ->assertDispatched('open-transaction-modal');
    }

    public function test_save_dispatches_close_transaction_modal_event_on_success(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '25.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->call('save')
            ->assertDispatched('close-transaction-modal');
    }

    public function test_save_does_not_dispatch_close_transaction_modal_event_when_validation_fails(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', 'invalid')
            ->set('amount', '25.00')
            ->set('date', '2024-06-15')
            ->set('is_recurring', false)
            ->call('save')
            ->assertNotDispatched('close-transaction-modal');
    }

    public function test_form_categories_are_filtered_by_transaction_type(): void
    {
        $user = User::factory()->create();

        $incomeParent = Category::factory()->for($user)->income()->create(['name' => 'Employment']);
        $expenseParent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);

        // Default type is expense — only expense categories in formCategories.
        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->assertViewHas('formCategories', fn ($cats) => $cats->contains('id', $expenseParent->id))
            ->assertViewHas('formCategories', fn ($cats) => $cats->doesntContain('id', $incomeParent->id));

        // Switch to income — only income categories.
        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_INCOME)
            ->assertViewHas('formCategories', fn ($cats) => $cats->contains('id', $incomeParent->id))
            ->assertViewHas('formCategories', fn ($cats) => $cats->doesntContain('id', $expenseParent->id));
    }

    public function test_save_fails_when_category_type_does_not_match_transaction_type(): void
    {
        $user = User::factory()->create();
        $incomeCategory = Category::factory()->for($user)->income()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '50.00')
            ->set('date', '2024-06-15')
            ->set('category_id', $incomeCategory->id)
            ->call('save')
            ->assertHasErrors(['category_id']);
    }

    public function test_updated_type_clears_category_id(): void
    {
        $user = User::factory()->create();
        $expenseCategory = Category::factory()->for($user)->expense()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('type', Transaction::TYPE_EXPENSE)
            ->set('category_id', $expenseCategory->id)
            ->set('type', Transaction::TYPE_INCOME)
            ->assertSet('category_id', null);
    }

    public function test_render_falls_back_to_scalar_filter_when_parent_not_found_in_collection(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        // Set filterParentCategory to a non-existent ID so firstWhere returns null.
        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterParentCategory', 99999)
            ->assertViewHas('transactions');
    }

    public function test_mount_normalises_an_invalid_filter_type_from_the_query_string(): void
    {
        $user = User::factory()->create();

        Livewire::withQueryParams(['type' => 'invalid'])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('filterType', null);
    }

    public function test_mount_keeps_a_valid_filter_type_from_the_query_string(): void
    {
        $user = User::factory()->create();

        Livewire::withQueryParams(['type' => Transaction::TYPE_INCOME])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('filterType', Transaction::TYPE_INCOME);
    }

    public function test_updated_filter_type_normalises_an_invalid_value_to_null(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterType', 'invalid')
            ->assertSet('filterType', null);
    }

    public function test_updated_filter_type_keeps_a_valid_expense_value(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('filterType', Transaction::TYPE_EXPENSE)
            ->assertSet('filterType', Transaction::TYPE_EXPENSE);
    }

    public function test_search_finds_older_transactions_and_clear_restores_the_selected_month(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);
        $older = Transaction::factory()->for($user)->create([
            'category_id' => null, 'description' => 'Vintage camera', 'date' => '2022-04-10',
        ]);
        $current = Transaction::factory()->for($user)->create([
            'category_id' => null, 'description' => 'June groceries', 'date' => '2024-06-10',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$current->id]);
        $testable->set('searchScope', 'history')->set('search', 'Vintage')
            ->assertSee('1 result · All history through today')
            ->assertDontSee('Excludes future recurring occurrences')
            ->assertDontSee('through today, including recurring occurrences')
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$older->id]);
        $testable->call('clearSearch')
            ->assertSet('search', '')
            ->assertDontSee('All history through today')
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$current->id]);
    }

    public function test_recorded_all_dates_scope_matches_category_counts_and_can_return_to_selected_month(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);
        $otherUser = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $child = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        $otherChild = Category::factory()->subcategoryOf($parent)->create(['name' => 'Restaurants']);
        $old = Transaction::factory()->for($user)->create(['category_id' => $child->id, 'type' => Transaction::TYPE_EXPENSE, 'date' => '2022-04-10']);
        $current = Transaction::factory()->for($user)->create(['category_id' => $otherChild->id, 'type' => Transaction::TYPE_EXPENSE, 'date' => '2024-06-10']);
        Transaction::factory()->for($otherUser)->create(['date' => '2024-06-10']);

        Livewire::withQueryParams(['scope' => 'all', 'category' => $parent->id])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('scope', 'all')
            ->assertSee('All recorded dates')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 2 && $items->pluck('id')->all() === [$current->id, $old->id])
            ->call('showSelectedMonth')
            ->assertSet('scope', 'month')
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$current->id]);

        Livewire::withQueryParams(['scope' => 'all', 'category' => $parent->id, 'subcategory' => $child->id])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $old->id);
    }

    public function test_clear_filters_restores_the_selected_month_and_all_transactions_in_it(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);
        $category = Category::factory()->for($user)->expense()->create();
        $current = Transaction::factory()->for($user)->for($category)->create(['type' => Transaction::TYPE_EXPENSE, 'date' => '2024-06-10']);
        Transaction::factory()->for($user)->for($category)->create(['type' => Transaction::TYPE_EXPENSE, 'date' => '2024-05-10']);

        Livewire::actingAs($user)->test(TransactionManager::class)
            ->set('scope', 'all')
            ->set('search', 'no match')
            ->set('filterParentCategory', $category->id)
            ->set('filterType', Transaction::TYPE_INCOME)
            ->call('clearFilters')
            ->assertSet('scope', 'month')
            ->assertSet('search', '')
            ->assertSet('filterParentCategory', null)
            ->assertSet('filterSubCategory', null)
            ->assertSet('filterType', null)
            ->assertSet('filterImportId', null)
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$current->id]);
    }

    public function test_search_trims_whitespace_and_matches_within_descriptions(): void
    {
        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);
        $current = Transaction::factory()->for($user)->create([
            'category_id' => null, 'description' => 'June groceries', 'date' => '2024-06-10',
        ]);
        $older = Transaction::factory()->for($user)->create([
            'category_id' => null, 'description' => 'Morning coffee shop', 'date' => '2022-04-10',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->set('searchScope', 'history')->set('search', '   ')
            ->assertDontSee('All history through today')
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$current->id]);
        $testable->set('search', '  coffee  ')
            ->assertSee('All history through today')
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$older->id]);
    }

    public function test_search_excludes_unmatched_categories(): void
    {
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $travel = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
        $match = Transaction::factory()->for($user)->create([
            'category_id' => $travel->id, 'type' => Transaction::TYPE_EXPENSE,
            'description' => 'Taxi', 'date' => '2022-01-01',
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $food->id, 'type' => Transaction::TYPE_EXPENSE,
            'description' => 'Lunch', 'date' => '2022-01-02',
        ]);

        Livewire::actingAs($user)->test(TransactionManager::class)
            ->set('searchScope', 'history')->set('search', 'Travel')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $match->id);
    }

    public function test_amount_search_accepts_whole_and_single_decimal_values_but_rejects_embedded_currency(): void
    {
        $user = User::factory()->create();
        $whole = Transaction::factory()->for($user)->create([
            'category_id' => null, 'amount' => '123.00', 'description' => 'Alpha', 'date' => '2022-01-01',
        ]);
        $decimal = Transaction::factory()->for($user)->create([
            'category_id' => null, 'amount' => '123.10', 'description' => 'Beta', 'date' => '2022-01-02',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->set('searchScope', 'history')->set('search', '123')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $whole->id);
        $testable->set('search', '123.1')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $decimal->id);
        $testable->set('search', '££123.00')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 0);
        $testable->set('search', '123.00£')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 0);
    }

    public function test_search_resets_page_after_save_delete_and_clear(): void
    {
        $user = User::factory()->create(['selected_month' => 6, 'selected_year' => 2024]);
        $oldest = null;
        foreach (range(1, 21) as $day) {
            $transaction = Transaction::factory()->for($user)->create([
                'category_id' => null, 'type' => Transaction::TYPE_EXPENSE,
                'description' => 'Marker item', 'date' => sprintf('2024-01-%02d', $day),
            ]);
            $oldest ??= $transaction;
        }

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->set('searchScope', 'history')->set('search', 'Marker')->call('nextPage');
        $testable->assertSet('paginators.page', 2);

        $testable->set('type', Transaction::TYPE_EXPENSE)
            ->set('amount', '1.00')
            ->set('date', '2024-06-15')
            ->set('description', 'Marker newest')
            ->call('save');
        $testable->assertHasNoErrors()->assertSet('paginators.page', 1)->assertSee('View saved entry');

        // Browser history restores the paginator property directly, bypassing nextPage().
        $testable->set('paginators.page', 2)
            ->assertSet('savedTransactionId', null)->assertSet('savedDate', null)
            ->assertViewHas('transactions', fn ($items): bool => $items->currentPage() === 2 && $items->count() === 2)
            ->assertDontSeeHtml('data-action-feedback');
        $testable->call('confirmDelete', $oldest->id)->call('delete');
        $testable->assertSet('paginators.page', 1);

        $testable->call('nextPage');
        $testable->assertSet('paginators.page', 2);
        $testable->call('clearSearch');
        $testable->assertSet('paginators.page', 1)->assertSet('search', '');
    }

    public function test_search_is_scoped_to_the_authenticated_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $own = Transaction::factory()->for($user)->create([
            'category_id' => null, 'description' => 'Private ledger entry', 'date' => '2021-01-01',
        ]);
        Transaction::factory()->for($other)->create([
            'category_id' => null, 'description' => 'Private ledger entry', 'date' => '2024-01-01',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('searchScope', 'history')->set('search', 'Private ledger entry')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $own->id);
    }

    public function test_search_matches_parent_and_child_categories_and_combines_filters(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
        $child = Category::factory()->subcategoryOf($parent)->create(['name' => 'Rail']);
        $otherChild = Category::factory()->subcategoryOf($parent)->create(['name' => 'Flights']);
        $incomeCategory = Category::factory()->for($user)->income()->create(['name' => 'Travel refund']);
        $rail = Transaction::factory()->for($user)->create([
            'category_id' => $child->id, 'type' => Transaction::TYPE_EXPENSE,
            'description' => 'Ticket', 'date' => '2022-01-01',
        ]);
        $flight = Transaction::factory()->for($user)->create([
            'category_id' => $otherChild->id, 'type' => Transaction::TYPE_EXPENSE,
            'description' => 'Ticket', 'date' => '2022-02-01',
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => $incomeCategory->id, 'type' => Transaction::TYPE_INCOME,
            'description' => 'Ticket', 'date' => '2022-03-01',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable
            ->set('searchScope', 'history')->set('search', 'Travel')
            ->set('filterParentCategory', $parent->id)
            ->set('filterType', Transaction::TYPE_EXPENSE)
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$flight->id, $rail->id]);
        $testable->set('filterSubCategory', $child->id)
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$rail->id]);
        $testable->set('search', 'Rail')
            ->assertViewHas('transactions', fn ($items): bool => $items->pluck('id')->all() === [$rail->id]);
    }

    public function test_search_matches_an_exact_currency_amount(): void
    {
        $user = User::factory()->create();
        $match = Transaction::factory()->for($user)->create([
            'category_id' => null, 'amount' => '1234.50', 'description' => 'First', 'date' => '2022-01-01',
        ]);
        Transaction::factory()->for($user)->create([
            'category_id' => null, 'amount' => '1234.51', 'description' => 'Second', 'date' => '2022-01-02',
        ]);

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('searchScope', 'history')->set('search', '£1,234.50')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $match->id);
    }

    public function test_search_and_category_filters_load_from_the_url_together(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $match = Transaction::factory()->for($user)->create([
            'category_id' => $category->id, 'type' => Transaction::TYPE_EXPENSE,
            'description' => 'Pasta', 'date' => '2020-01-01',
        ]);

        Livewire::withQueryParams(['search' => 'Pasta', 'within' => 'history', 'category' => $category->id, 'type' => 'expense'])
            ->actingAs($user)
            ->test(TransactionManager::class)
            ->assertSet('search', 'Pasta')
            ->assertSet('filterParentCategory', $category->id)
            ->assertSee('All history through today')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $match->id);
    }

    public function test_search_paginates_newest_first_and_resets_page_when_query_or_filters_change(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $otherCategory = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);

        foreach (range(1, 21) as $day) {
            Transaction::factory()->for($user)->create([
                'category_id' => $category->id, 'type' => Transaction::TYPE_EXPENSE,
                'description' => 'Searchable item', 'date' => sprintf('2024-01-%02d', $day),
            ]);
        }

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->set('searchScope', 'history')->set('search', 'Searchable')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 21 && $items->count() === 20
                && $items->first()->date->toDateString() === '2024-01-21');
        $testable->call('nextPage')
            ->assertSet('paginators.page', 2)
            ->assertViewHas('transactions', fn ($items): bool => $items->count() === 1);

        $testable->set('search', 'item')
            ->assertSet('paginators.page', 1);
        $testable->call('nextPage')->set('filterParentCategory', $category->id)
            ->assertSet('paginators.page', 1);
        $testable->call('nextPage')->set('filterSubCategory', $otherCategory->id)
            ->assertSet('paginators.page', 1);
        $testable->call('nextPage')->set('filterType', Transaction::TYPE_INCOME)
            ->assertSet('paginators.page', 1);
        $testable->call('clearSearch')->assertSet('paginators.page', 1);

        $testable->call('clearFilters');
        $testable->set('search', 'Searchable')->call('nextPage')->assertSet('paginators.page', 2);
        $testable->call('clearFilters')->assertSet('paginators.page', 1);

        $testable->set('search', 'Searchable')->call('nextPage')->assertSet('paginators.page', 2);
        $testable->call('showSelectedMonth')->assertSet('paginators.page', 1);
    }

    public function test_search_displays_historical_occurrences_and_can_delete_one_without_deleting_the_series(): void
    {
        Carbon::setTestNow('2024-03-01');
        $user = User::factory()->create();
        $series = Transaction::factory()->for($user)->recurring()->create([
            'category_id' => null, 'description' => 'Recurring rent', 'date' => '2024-01-01',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable
            ->set('searchScope', 'history')->set('search', 'Recurring rent')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 3
                && $items->pluck('date')->map->toDateString()->all() === ['2024-03-01', '2024-02-01', '2024-01-01'])
            ->assertSee('Recurring occurrence')
            ->assertSee('Edit occurrence')->assertSee('Delete occurrence')
            ->assertDontSee('Recurring series · Started')
            ->assertSeeHtml('wire:click="confirmDelete(' . $series->id . ", '2024-03-01')\"");
        $testable->call('confirmDelete', $series->id, '2024-03-01')
            ->assertSee('Delete this occurrence')
            ->call('delete')
            ->assertHasNoErrors()
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 2
                && $items->pluck('date')->map->toDateString()->all() === ['2024-02-01', '2024-01-01']);

        $this->assertSame('2024-01-01', $series->refresh()->date->toDateString());
        $this->assertDatabaseCount('transactions', 1);
        $this->assertTrue($series->occurrenceExceptions()->whereDate('date', '2024-03-01')->exists());
        $testable->call('edit', $series->id)->assertSet('date', '2024-01-01');
    }

    public function test_search_includes_today_and_respects_anchored_dates_skips_end_dates_and_filters(): void
    {
        Carbon::setTestNow('2024-04-30 00:01:00');
        $user = User::factory()->create(['selected_month' => 1, 'selected_year' => 2024]);
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);
        $series = Transaction::factory()->for($user)->for($category)->recurring()->create([
            'description' => 'Rent', 'date' => '2024-01-31', 'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);
        $series->occurrenceExceptions()->create(['date' => '2024-02-29']);
        $ended = Transaction::factory()->for($user)->for($category)->recurring()->create([
            'description' => 'Rent', 'date' => '2024-02-01', 'recurring_until' => '2024-03-01',
            'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);
        $today = Transaction::factory()->for($user)->for($category)->create([
            'description' => 'Rent', 'date' => '2024-04-30', 'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);
        Transaction::factory()->for($user)->for($category)->create([
            'description' => 'Rent', 'date' => '2024-05-01', 'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);
        Transaction::factory()->for($user)->for($category)->recurring()->create([
            'description' => 'Rent', 'date' => '2024-05-01', 'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);
        $incomeCategory = Category::factory()->for($user)->income()->create();
        Transaction::factory()->for($user)->for($incomeCategory)->recurring()->create([
            'description' => 'Rent', 'date' => '2024-01-01', 'amount' => '1234.50', 'type' => Transaction::TYPE_INCOME,
        ]);
        Transaction::factory()->for($user)->recurring()->create([
            'description' => 'Rent', 'date' => '2024-01-01', 'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);
        Transaction::factory()->for(User::factory())->recurring()->create([
            'description' => 'Rent', 'date' => '2024-01-01', 'amount' => '1234.50', 'type' => Transaction::TYPE_EXPENSE,
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class)
            ->set('filterParentCategory', $category->id)
            ->set('filterType', Transaction::TYPE_EXPENSE);
        foreach (['Rent', 'Housing', '£1,234.50'] as $search) {
            $testable->set('searchScope', 'history')->set('search', $search)
                ->assertViewHas('transactions', fn ($items): bool => $items->total() === 6
                    && $items->pluck('id')->all() === [$today->id, $series->id, $series->id, $ended->id, $ended->id, $series->id]
                    && $items->pluck('date')->map->toDateString()->all() === [
                        '2024-04-30', '2024-04-30', '2024-03-31', '2024-03-01', '2024-02-01', '2024-01-31',
                    ]);
        }
    }

    public function test_search_paginates_occurrences_with_saved_entries_in_date_and_id_order(): void
    {
        Carbon::setTestNow('2024-05-27');
        $user = User::factory()->create();
        $oneOff = Transaction::factory()->for($user)->create([
            'category_id' => null, 'description' => 'Extra payment', 'date' => '2024-05-27',
        ]);
        $series = Transaction::factory()->for($user)->recurring('weekly')->create([
            'category_id' => null, 'description' => 'Weekly payment', 'date' => '2024-01-01',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->set('searchScope', 'history')->set('search', 'payment')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 23 && $items->count() === 20
                && $items->take(2)->pluck('id')->all() === [$series->id, $oneOff->id]);
        $testable->call('nextPage')
            ->assertViewHas('transactions', fn ($items): bool => $items->count() === 3
                && $items->pluck('date')->map->toDateString()->all() === ['2024-01-15', '2024-01-08', '2024-01-01']);
        $testable->set('search', 'Weekly')
            ->assertSet('paginators.page', 1)
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 22 && $items->count() === 20);
    }

    #[TestWith(['payment'])]
    #[TestWith([''])]
    public function test_transaction_pagination_has_twenty_rows_and_uses_the_transactions_route(string $search): void
    {
        $user = User::factory()->create();
        $transactions = Transaction::factory()->for($user)->count(21)->create([
            'category_id' => null, 'description' => 'Payment', 'date' => '2024-01-01',
        ])->sortByDesc('id')->values();
        $paginators = [];
        view()->composer('livewire.transactions.manager', function (View $view) use (&$paginators): void {
            $paginators[] = $view->getData()['transactions'];
        });

        $this->actingAs($user)->get(route('transactions', ['scope' => 'all', 'search' => $search]))->assertOk();
        $this->assertCount(1, $paginators);
        $firstPage = $paginators[0];
        $this->assertInstanceOf(LengthAwarePaginator::class, $firstPage);
        $this->assertSame(21, $firstPage->total());
        $this->assertSame(20, $firstPage->perPage());
        $this->assertSame(1, $firstPage->currentPage());
        $this->assertSame(2, $firstPage->lastPage());
        $this->assertSame($transactions->take(20)->pluck('id')->all(), $firstPage->pluck('id')->all());
        $this->assertSame('transactions?page=2', $firstPage->nextPageUrl());

        $this->get(route('transactions', ['scope' => 'all', 'search' => $search, 'page' => 2]))->assertOk();
        $this->assertCount(2, $paginators);
        $secondPage = $paginators[1];
        $this->assertInstanceOf(LengthAwarePaginator::class, $secondPage);
        $this->assertSame(20, $secondPage->perPage());
        $this->assertSame(2, $secondPage->currentPage());
        $this->assertSame($transactions->skip(20)->pluck('id')->all(), $secondPage->pluck('id')->all());
        $this->assertSame('transactions?page=1', $secondPage->previousPageUrl());
        $this->assertNull($secondPage->nextPageUrl());
    }

    public function test_all_recorded_dates_still_shows_each_saved_series_once(): void
    {
        Carbon::setTestNow('2024-03-01');
        $user = User::factory()->create();
        $series = Transaction::factory()->for($user)->recurring()->create([
            'category_id' => null, 'description' => 'Recurring rent', 'date' => '2024-01-01',
        ]);

        $testable = Livewire::actingAs($user)->test(TransactionManager::class);
        $testable->set('scope', 'all')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1 && $items->first()->id === $series->id)
            ->assertSee('Recurring series · Started 1 Jan 2024')
            ->assertSee('Delete series');
        $testable->set('search', 'rent')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 3);
        $testable->call('clearSearch')
            ->assertViewHas('transactions', fn ($items): bool => $items->total() === 1);
    }

    public function test_search_empty_state_mentions_active_filters(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(TransactionManager::class)
            ->set('search', 'No matching entry')
            ->assertSee('No transactions match this search.')
            ->set('filterType', Transaction::TYPE_EXPENSE)
            ->assertSee('No transactions match this search and the active filters.')
            ->call('clearSearch')
            ->assertSee('No transactions found for this period with the active filters.');
    }
}

class TransactionManagerWithHigherMinimum extends TransactionManager
{
    /** @return array<string, list<mixed>> */
    protected function rules(): array
    {
        $rules = parent::rules();
        $rules['amount'] = ['required', 'numeric', 'min:1000'];

        return $rules;
    }
}
