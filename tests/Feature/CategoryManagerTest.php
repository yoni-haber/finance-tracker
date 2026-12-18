<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Categories\CategoryManager;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

final class CategoryManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_shows_only_authenticated_users_categories(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $ownIncome = Category::factory()->for($user)->income()->create(['name' => 'Salary']);
        Category::factory()->for($otherUser)->income()->create(['name' => 'Other']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->assertViewHas('incomeParents', fn ($parents): bool => $parents->count() === 1 && $parents->first()->id === $ownIncome->id);
    }

    public function test_render_income_and_expense_sections_are_separate(): void
    {
        $user = User::factory()->create();

        $incomeParent = Category::factory()->for($user)->income()->create(['name' => 'Employment']);
        $expenseParent = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->assertViewHas('incomeParents', fn ($p) => $p->contains('id', $incomeParent->id))
            ->assertViewHas('expenseParents', fn ($p) => $p->contains('id', $expenseParent->id))
            ->assertViewHas('incomeParents', fn ($p) => $p->doesntContain('id', $expenseParent->id))
            ->assertViewHas('expenseParents', fn ($p) => $p->doesntContain('id', $incomeParent->id));
    }

    public function test_transaction_counts_link_to_recorded_parent_and_subcategory_views(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $child = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        Transaction::factory()->for($user)->create(['category_id' => $parent->id, 'type' => Transaction::TYPE_EXPENSE]);
        Transaction::factory()->for($user)->create(['category_id' => $child->id, 'type' => Transaction::TYPE_EXPENSE]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->assertDontSee('Your category structure')
            ->assertDontSee('Subcategories sit under their parent')
            ->assertSeeHtmlInOrder(['category-income-heading', 'category-expenses-heading'])
            ->assertSeeHtml('href="' . str_replace('&', '&amp;', route('transactions', ['scope' => 'all', 'category' => $parent->id])) . '"')
            ->assertSeeHtml('href="' . str_replace('&', '&amp;', route('transactions', ['scope' => 'all', 'category' => $parent->id, 'subcategory' => $child->id])) . '"')
            ->assertSee('2 transactions total')
            ->assertSee('1 transaction');
    }

    public function test_changing_parent_reporting_treatment_warns_about_child_activity_and_budgets(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $child = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        Transaction::factory()->count(2)->for($user)->for($parent)->create(['type' => Transaction::TYPE_EXPENSE]);
        Transaction::factory()->count(3)->for($user)->for($child)->create(['type' => Transaction::TYPE_EXPENSE]);
        Budget::factory()->for($user)->for($parent, 'category')->create();

        $testable = Livewire::actingAs($user)->test(CategoryManager::class);
        $testable->call('edit', $parent->id);
        $testable->assertViewHas('editingCategoryImpact', [
            'treatment' => Category::TREATMENT_SPENDING,
            'transactions' => 5,
            'budgets' => 1,
        ]);
        $testable->set('expenseTreatment', Category::TREATMENT_SAVING)
            ->assertSee('This will reclassify 5 existing transactions')
            ->assertSee('budgets before making this change.');
    }

    public function test_render_parent_options_filtered_by_selected_type(): void
    {
        $user = User::factory()->create();

        $incomeParent = Category::factory()->for($user)->income()->create(['name' => 'Employment']);
        $expenseParent = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);

        // Default type is expense — only expense parents should appear in parentOptions.
        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->assertViewHas('parentOptions', fn ($p) => $p->contains('id', $expenseParent->id))
            ->assertViewHas('parentOptions', fn ($p) => $p->doesntContain('id', $incomeParent->id));
    }

    public function test_render_parent_options_exclude_category_being_edited(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->assertViewHas('parentOptions', fn ($parents): bool => !$parents->contains('id', $category->id));
    }

    public function test_save_creates_income_parent_category(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'income')
            ->set('name', 'Employment')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('categories', [
            'user_id' => $user->id,
            'name' => 'Employment',
            'type' => 'income',
            'parent_id' => null,
        ]);
    }

    public function test_save_creates_expense_parent_category(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('name', 'Housing')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('categories', [
            'user_id' => $user->id,
            'name' => 'Housing',
            'type' => 'expense',
            'parent_id' => null,
        ]);
    }

    public function test_save_creates_subcategory_under_matching_parent(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('parentId', $parent->id)
            ->set('name', 'Groceries')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('categories', [
            'user_id' => $user->id,
            'name' => 'Groceries',
            'type' => 'expense',
            'parent_id' => $parent->id,
        ]);
    }

    public function test_save_rejects_subcategory_under_wrong_type_parent(): void
    {
        $user = User::factory()->create();
        $incomeParent = Category::factory()->for($user)->income()->create(['name' => 'Employment']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')      // expense, but parent is income
            ->set('parentId', $incomeParent->id)
            ->set('name', 'Groceries')
            ->call('save')
            ->assertHasErrors('parentId');
    }

    public function test_save_rejects_subcategory_of_a_subcategory(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);

        // Attempt to set $sub as the parent (third level — not allowed).
        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('parentId', $sub->id)
            ->set('name', 'Organic')
            ->call('save')
            ->assertHasErrors('parentId');
    }

    public function test_save_rejects_duplicate_parent_name_for_same_type(): void
    {
        $user = User::factory()->create();
        Category::factory()->for($user)->expense()->create(['name' => 'Housing']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('name', 'Housing')
            ->call('save')
            ->assertHasErrors('name');
    }

    public function test_save_allows_same_name_for_different_types(): void
    {
        $user = User::factory()->create();
        Category::factory()->for($user)->income()->create(['name' => 'Consulting']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('name', 'Consulting')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_save_rejects_duplicate_subcategory_name_under_same_parent(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('parentId', $parent->id)
            ->set('name', 'Groceries')
            ->call('save')
            ->assertHasErrors('name');
    }

    public function test_edit_loads_all_fields_including_type_and_parent(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $sub->id)
            ->assertSet('categoryId', $sub->id)
            ->assertSet('name', 'Groceries')
            ->assertSet('type', 'expense')
            ->assertSet('parentId', $parent->id);
    }

    public function test_edit_returns_404_for_another_users_category(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherCategory = Category::factory()->for($otherUser)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $otherCategory->id)
            ->assertStatus(404);
    }

    public function test_save_updates_existing_category(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Old Name']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('name', 'New Name')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Category saved.');

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'New Name']);
    }

    public function test_save_blocks_structural_change_when_category_has_children(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create();
        Category::factory()->subcategoryOf($parent)->create();

        $component = Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $parent->id)
            ->assertSet('editingStructureLocked', true)
            ->set('type', Category::TYPE_INCOME)
            ->call('save')
            ->assertHasErrors([
                'save' => 'A category with subcategories, transactions, or budgets cannot change type or parent. Rename it instead.',
            ]);

        $this->assertSame(Category::TYPE_EXPENSE, $parent->fresh()?->type);
        $this->assertSame(
            ['A category with subcategories, transactions, or budgets cannot change type or parent. Rename it instead.'],
            $component->instance()->getErrorBag()->get('save'),
        );
    }

    public function test_save_blocks_parent_change_when_category_has_transactions(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create();
        $newParent = Category::factory()->for($user)->expense()->create();
        Transaction::factory()->for($user)->for($parent)->create(['type' => Transaction::TYPE_EXPENSE]);

        $component = Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $parent->id)
            ->set('parentId', $newParent->id)
            ->call('save')
            ->assertHasErrors([
                'save' => 'A category with subcategories, transactions, or budgets cannot change type or parent. Rename it instead.',
            ]);

        $this->assertNull($parent->fresh()?->parent_id);
        $this->assertSame(
            ['A category with subcategories, transactions, or budgets cannot change type or parent. Rename it instead.'],
            $component->instance()->getErrorBag()->get('save'),
        );
    }

    public function test_delete_succeeds_when_category_has_no_transactions_or_budgets(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('confirmDelete', $category->id)
            ->call('delete')
            ->assertSee('Category removed.')
            ->assertSeeHtml('data-action-feedback role="status"');

        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    }

    public function test_delete_blocked_when_category_has_transactions(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        Transaction::factory()->for($user)->for($category)->create([
            'category_id' => $category->id,
            'type' => Transaction::TYPE_EXPENSE,
        ]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('confirmDelete', $category->id)
            ->assertSee('Cannot delete')
            ->assertSeeHtml('data-action-error role="alert"');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    }

    public function test_delete_blocked_when_parent_child_has_transactions(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);
        Transaction::factory()->for($user)->for($sub)->create(['type' => 'expense']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('confirmDelete', $parent->id)
            ->assertSee('Cannot delete')
            ->assertSeeHtml('data-action-error role="alert"');

        $this->assertDatabaseHas('categories', ['id' => $parent->id]);
        $this->assertDatabaseHas('categories', ['id' => $sub->id]);
    }

    public function test_delete_blocked_when_category_has_budgets(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        Budget::factory()->for($user)->for($category)->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('confirmDelete', $category->id)
            ->assertSee('Cannot delete')
            ->assertSeeHtml('data-action-error role="alert"');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    }

    public function test_delete_parent_also_deletes_empty_children(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $sub = Category::factory()->subcategoryOf($parent)->create(['name' => 'Groceries']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('confirmDelete', $parent->id)
            ->call('delete')
            ->assertSee('Category removed.');

        $this->assertDatabaseMissing('categories', ['id' => $parent->id]);
        $this->assertDatabaseMissing('categories', ['id' => $sub->id]);
    }

    public function test_delete_silently_ignores_another_users_category(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherCategory = Category::factory()->for($otherUser)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('confirmDelete', $otherCategory->id);

        $this->assertDatabaseHas('categories', ['id' => $otherCategory->id]);
    }

    public function test_updated_type_clears_parent_id(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create(['name' => 'Food']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('parentId', $parent->id)
            ->set('type', 'income')
            ->assertSet('parentId', null)
            ->assertSet('expenseTreatment', Category::TREATMENT_SPENDING)
            ->assertSet('editingStructureLocked', false);
    }

    public function test_updated_type_keeps_structure_locked_only_for_an_edited_category_with_dependencies(): void
    {
        $user = User::factory()->create();
        $empty = Category::factory()->for($user)->expense()->create();
        $used = Category::factory()->for($user)->expense()->create();
        Transaction::factory()->for($user)->for($used)->create([
            'type' => Transaction::TYPE_EXPENSE,
        ]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $empty->id)
            ->assertSet('editingStructureLocked', false)
            ->set('type', Category::TYPE_INCOME)
            ->assertSet('editingStructureLocked', false);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $used->id)
            ->assertSet('editingStructureLocked', true)
            ->set('type', Category::TYPE_INCOME)
            ->assertSet('editingStructureLocked', true);
    }

    public function test_updated_type_treats_a_missing_edited_category_as_unlocked(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('categoryId', 999999)
            ->set('type', Category::TYPE_INCOME)
            ->assertSet('editingStructureLocked', false)
            ->assertSet('parentId', null)
            ->assertSet('expenseTreatment', Category::TREATMENT_SPENDING);
    }

    public function test_reset_form_clears_all_fields_to_defaults(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->income()->create(['name' => 'Salary']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->assertSet('name', 'Salary')
            ->call('resetForm')
            ->assertSet('categoryId', null)
            ->assertSet('name', '')
            ->assertSet('type', Category::TYPE_EXPENSE)
            ->assertSet('parentId', null)
            ->assertSet('expenseTreatment', Category::TREATMENT_SPENDING)
            ->assertSet('editingStructureLocked', false);
    }

    public function test_open_modal_dispatches_event_and_resets_form(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->income()->create(['name' => 'Salary']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->assertSet('categoryId', $category->id)
            ->call('openModal')
            ->assertDispatched('open-category-modal')
            ->assertSet('categoryId', null)
            ->assertSet('name', '');
    }

    public function test_edit_dispatches_open_category_modal_event(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->assertDispatched('open-category-modal');
    }

    public function test_save_dispatches_close_category_modal_on_success(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'expense')
            ->set('name', 'Housing')
            ->call('save')
            ->assertDispatched('close-category-modal');
    }

    public function test_save_does_not_dispatch_close_category_modal_on_validation_failure(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', '')
            ->call('save')
            ->assertNotDispatched('close-category-modal');
    }

    public function test_save_flashes_status_after_creating_category(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('type', 'income')
            ->set('name', 'Employment')
            ->call('save')
            ->assertSee('Category saved.');
    }

    public function test_save_fails_validation_when_name_is_empty(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', '')
            ->call('save')
            ->assertHasErrors(['name']);
    }

    public function test_save_fails_validation_when_name_exceeds_255_characters(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', str_repeat('a', 256))
            ->call('save')
            ->assertHasErrors(['name']);
    }

    public function test_save_cannot_update_another_users_category(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherCategory = Category::factory()->for($otherUser)->expense()->create(['name' => 'Original']);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('categoryId', $otherCategory->id)
            ->set('type', 'expense')
            ->set('name', 'Hijacked')
            ->call('save')
            ->assertHasErrors('save');

        $this->assertDatabaseHas('categories', ['id' => $otherCategory->id, 'name' => 'Original']);
    }

    public function test_delete_returns_early_when_deleting_id_is_null(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->assertSet('deletingId', null)
            ->call('delete')
            ->assertNotDispatched('close-delete-category-modal');
    }

    public function test_delete_returns_when_no_category_found_with_deleting_id(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('deletingId', 999) // no related children categories
            ->call('delete')
            ->assertDispatched('close-delete-category-modal')
            ->assertDontSee('Category removed.');
    }

    public function test_delete_returns_when_category_has_transactions(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        $transaction = Transaction::factory()->for($user)->for($category)->create([
            'type' => Transaction::TYPE_EXPENSE,
        ]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('deletingId', $category->id)
            ->call('delete')
            ->assertDispatched('close-delete-category-modal')
            ->assertSee('Cannot delete — category has transactions. Rename it instead.')
            ->assertSeeHtml('data-action-error role="alert"')
            ->assertDontSee('Category removed.');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id]);
    }

    public function test_delete_returns_when_category_has_budgets(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        $budget = Budget::factory()->for($user)->for($category)->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('deletingId', $category->id)
            ->call('delete')
            ->assertDispatched('close-delete-category-modal')
            ->assertSee('Cannot delete — category has budgets. Remove the budgets first.')
            ->assertSeeHtml('data-action-error role="alert"')
            ->assertDontSee('Category removed.');

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
        $this->assertDatabaseHas('budgets', ['id' => $budget->id]);
    }

    public function test_save_creates_expense_parent_with_reporting_treatment(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', 'Investments')
            ->set('type', Category::TYPE_EXPENSE)
            ->set('expenseTreatment', Category::TREATMENT_INVESTMENT)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('categories', [
            'user_id' => $user->id,
            'name' => 'Investments',
            'expense_treatment' => Category::TREATMENT_INVESTMENT,
        ]);
    }

    public function test_save_rejects_an_unsupported_expense_treatment(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', 'Invalid treatment')
            ->set('type', Category::TYPE_EXPENSE)
            ->set('expenseTreatment', 'unsupported')
            ->call('save')
            ->assertHasErrors(['expenseTreatment' => 'in']);

        $this->assertDatabaseMissing('categories', [
            'user_id' => $user->id,
            'name' => 'Invalid treatment',
        ]);
    }

    public function test_subcategory_stores_no_treatment_and_inherits_parent_treatment(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create([
            'expense_treatment' => Category::TREATMENT_SAVING,
        ]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', 'Emergency fund')
            ->set('type', Category::TYPE_EXPENSE)
            ->set('parentId', $parent->id)
            ->set('expenseTreatment', Category::TREATMENT_INVESTMENT)
            ->call('save')
            ->assertHasNoErrors();

        $category = Category::query()->where('name', 'Emergency fund')->firstOrFail();
        $this->assertNull($category->expense_treatment);
        $this->assertSame(Category::TREATMENT_SAVING, $category->effectiveExpenseTreatment());
    }

    public function test_cannot_reclassify_category_with_a_budget_as_saving(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        Budget::factory()->for($user)->for($category)->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('expenseTreatment', Category::TREATMENT_SAVING)
            ->call('save')
            ->assertHasErrors('save');

        $freshCategory = $category->fresh();

        $this->assertInstanceOf(Category::class, $freshCategory);
        $this->assertSame(Category::TREATMENT_SPENDING, $freshCategory->expense_treatment);
    }

    public function test_investment_category_with_a_goal_cannot_be_reclassified_as_spending(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create([
            'expense_treatment' => Category::TREATMENT_INVESTMENT,
        ]);
        Budget::factory()->for($user)->for($category)->create();

        Livewire::actingAs($user)->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('expenseTreatment', Category::TREATMENT_SPENDING)
            ->assertSee('budgets before making this change.')
            ->call('save')->assertHasErrors('save');

        $freshCategory = $category->fresh();
        $this->assertInstanceOf(Category::class, $freshCategory);
        $this->assertSame(Category::TREATMENT_INVESTMENT, $freshCategory->expense_treatment);
    }

    public function test_category_without_budgets_can_be_reclassified_as_saving(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('expenseTreatment', Category::TREATMENT_SAVING)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'expense_treatment' => Category::TREATMENT_SAVING,
        ]);
    }

    public function test_category_with_budgets_can_remain_spending_when_edited(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Housing']);
        Budget::factory()->for($user)->for($category)->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('name', 'Home')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('categories', [
            'id' => $category->id,
            'name' => 'Home',
            'expense_treatment' => Category::TREATMENT_SPENDING,
        ]);
    }

    public function test_editing_an_income_category_defaults_hidden_treatment_state_to_spending(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->income()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->assertSet('expenseTreatment', Category::TREATMENT_SPENDING);
    }

    public function test_editing_an_investment_category_preserves_its_treatment(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create([
            'expense_treatment' => Category::TREATMENT_INVESTMENT,
        ]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->assertSet('expenseTreatment', Category::TREATMENT_INVESTMENT);
    }

    public function test_selecting_a_parent_resets_hidden_treatment_state_to_spending(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('expenseTreatment', Category::TREATMENT_INVESTMENT)
            ->set('parentId', $parent->id)
            ->assertSet('expenseTreatment', Category::TREATMENT_SPENDING);
    }

    public function test_expense_badges_match_report_series_and_form_omits_historical_copy(): void
    {
        $user = User::factory()->create();
        Category::factory()->for($user)->expense()->create([
            'name' => 'Investments',
            'expense_treatment' => Category::TREATMENT_INVESTMENT,
        ]);

        Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SPENDING]);

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->assertSeeHtml('class="finance-tag" data-finance="invested">Investment</span>')
            ->assertSeeHtml('class="finance-tag" data-finance="savings">Saving</span>')
            ->assertSeeHtml('class="finance-tag" data-finance="spending">Spending</span>')
            ->assertDontSee('Changing this also recalculates historical dashboards and reports.');
    }

    public function test_save_allows_an_empty_category_to_change_type(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('type', Category::TYPE_INCOME)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('close-category-modal');

        $freshCategory = $category->fresh();
        $this->assertInstanceOf(Category::class, $freshCategory);
        $this->assertSame(Category::TYPE_INCOME, $freshCategory->type);
        $this->assertNull($freshCategory->parent_id);
    }

    public function test_save_catches_domain_exception_when_updating_and_returns_without_success_actions(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Original']);

        Category::updating(static function (Category $category): void {
            if ($category->name === 'Rejected by model') {
                throw new DomainException('Model rejected the update.');
            }
        });

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('name', 'Rejected by model')
            ->call('save')
            ->assertHasErrors(['save' => 'Model rejected the update.'])
            ->assertNotDispatched('close-category-modal')
            ->assertDontSee('Category saved.');

        $this->assertSame('Original', $category->fresh()?->name);
    }

    public function test_save_catches_domain_exception_when_creating_and_returns_without_success_actions(): void
    {
        $user = User::factory()->create();

        Category::creating(static function (Category $category): void {
            if ($category->name === 'Rejected by model') {
                throw new DomainException('Model rejected the create.');
            }
        });

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', 'Rejected by model')
            ->call('save')
            ->assertHasErrors(['save' => 'Model rejected the create.'])
            ->assertNotDispatched('close-category-modal')
            ->assertDontSee('Category saved.');

        $this->assertDatabaseMissing('categories', [
            'user_id' => $user->id,
            'name' => 'Rejected by model',
        ]);
    }

    public function test_save_catches_database_uniqueness_race_when_updating(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Original']);
        $inserted = false;

        Category::updating(static function (Category $category) use (&$inserted): void {
            if ($category->name !== 'Raced update' || $inserted) {
                return;
            }

            $inserted = true;
            DB::table('categories')->insert([
                'user_id' => $category->user_id,
                'name' => $category->name,
                'type' => $category->type,
                'expense_treatment' => $category->expense_treatment,
                'parent_id' => $category->parent_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->call('edit', $category->id)
            ->set('name', 'Raced update')
            ->call('save')
            ->assertHasErrors(['name' => 'A category with this name already exists.'])
            ->assertNotDispatched('close-category-modal')
            ->assertDontSee('Category saved.');

        $this->assertSame('Original', $category->fresh()?->name);
        $this->assertDatabaseCount('categories', 2);
    }

    public function test_save_catches_database_uniqueness_race_when_creating(): void
    {
        $user = User::factory()->create();
        $inserted = false;

        Category::creating(static function (Category $category) use (&$inserted): void {
            if ($category->name !== 'Raced create' || $inserted) {
                return;
            }

            $inserted = true;
            DB::table('categories')->insert([
                'user_id' => $category->user_id,
                'name' => $category->name,
                'type' => $category->type,
                'expense_treatment' => $category->expense_treatment,
                'parent_id' => $category->parent_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Livewire::actingAs($user)
            ->test(CategoryManager::class)
            ->set('name', 'Raced create')
            ->call('save')
            ->assertHasErrors(['name' => 'A category with this name already exists.'])
            ->assertNotDispatched('close-category-modal')
            ->assertDontSee('Category saved.');

        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseHas('categories', [
            'user_id' => $user->id,
            'name' => 'Raced create',
        ]);
    }
}
