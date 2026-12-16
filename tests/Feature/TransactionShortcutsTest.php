<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Transactions\TransactionManager;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class TransactionShortcutsTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_entries_inherit_the_category_subcategory_and_direction_filters(): void
    {
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->income()->create();
        $child = Category::factory()->subcategoryOf($parent)->create();

        Livewire::actingAs($user)->withQueryParams(['category' => $parent->id, 'new' => 1])
            ->test(TransactionManager::class)
            ->assertSet('category_id', $parent->id)->assertSet('type', 'income')
            ->set('filterSubCategory', $child->id)->call('openModal')
            ->assertSet('type', 'income')->assertSet('category_id', $child->id)
            ->set('amount', '42.30')->set('description', 'New filtered entry')->call('save')
            ->assertHasNoErrors()->assertSee('New filtered entry')
            ->set('filterType', 'expense')->call('openModal')
            ->assertSet('category_id', null)->assertSet('type', 'expense')
            ->set('filterParentCategory', Transaction::FILTER_UNCATEGORISED)->set('filterType', 'income')
            ->call('openModal')->assertSet('category_id', null)->assertSet('type', 'income')
            ->set('filterParentCategory', Category::factory()->expense()->create()->id)
            ->set('filterType', null)->call('openModal')->assertSet('category_id', null)->assertSet('type', 'expense');
    }

    public function test_opening_a_new_entry_without_a_category_skips_the_category_lookup(): void
    {
        $manager = Livewire::actingAs(User::factory()->create())->test(TransactionManager::class)->instance();
        $this->assertInstanceOf(TransactionManager::class, $manager);

        // Isolate the action from the queries needed to render the dropdowns.
        $this->expectsDatabaseQueryCount(0);
        foreach ([null, 0, Transaction::FILTER_UNCATEGORISED] as $filter) {
            $manager->filterParentCategory = $filter;
            $manager->openModal();
            $this->assertNull($manager->category_id);
        }
    }

    public function test_shortcuts_rank_frequent_categories_and_promote_previous_descriptions_for_this_user_and_direction(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        foreach (['Food' => 5, 'Rail' => 4, 'Rent' => 3, 'Books' => 2] as $name => $count) {
            $category = Category::factory()->for($user)->expense()->create(['name' => $name]);
            Transaction::factory()->count($count)->for($user)->for($category)->create([
                'type' => 'expense', 'description' => $name === 'Books' ? '  High Street Books ' : $name,
            ]);
        }
        $income = Category::factory()->for($user)->income()->create(['name' => 'Wages']);
        Transaction::factory()->count(7)->for($user)->for($income)->create(['type' => 'income', 'description' => 'High Street Books']);
        $private = Category::factory()->for($other)->expense()->create(['name' => 'Private']);
        Transaction::factory()->count(9)->for($other)->for($private)->create(['type' => 'expense', 'description' => 'High Street Books']);
        Transaction::factory()->for($user)->create(['category_id' => null, 'description' => 'High Street Books']);
        $manager = Livewire::actingAs($user)->test(TransactionManager::class)->instance();
        $this->assertInstanceOf(TransactionManager::class, $manager);
        $frequent = $manager->categoryShortcuts('expense', '');
        $this->assertSame(['Food', 'Rail', 'Rent'], array_column($frequent, 'name'));
        $this->assertSame([false, false, false], array_column($frequent, 'suggested'));
        $matches = $manager->categoryShortcuts('expense', ' high street books ');
        $this->assertSame(['Books', 'Food', 'Rail'], array_column($matches, 'name'));
        $this->assertSame([true, false, false], array_column($matches, 'suggested'));
        $this->assertSame([['id' => $income->id, 'name' => 'Wages', 'suggested' => true]], $manager->categoryShortcuts('income', 'High Street Books'));
    }

    public function test_month_search_keeps_the_original_transaction_table_and_mobile_amounts(): void
    {
        $user = User::factory()->create();
        $user->transactions()->create([
            'type' => 'expense', 'description' => 'Station shop', 'amount' => 12, 'date' => today(),
        ]);

        Livewire::actingAs($user)->test(TransactionManager::class)
            ->set('searchScope', 'month')->set('search', 'Station shop')
            ->assertSeeHtmlInOrder(['Date', 'Category', 'Direction', 'Amount', 'Description', 'Actions', 'Money out', '£12.00', 'Station shop', 'Edit', 'Delete'])
            ->assertSeeHtmlInOrder(['Station shop', '−£12.00', 'Edit', 'Delete'])
            ->assertDontSee('Duplicate');
    }

    public function test_month_search_only_loads_one_offs_in_the_selected_month_and_eligible_series(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        $user->transactions()->createMany([
            ['type' => 'expense', 'description' => 'Gym joining fee', 'amount' => 10, 'date' => '2026-11-30'],
            ['type' => 'expense', 'description' => 'Gym class', 'amount' => 15, 'date' => '2026-12-01'],
            ['type' => 'expense', 'description' => 'Gym booking', 'amount' => 20, 'date' => '2027-01-01'],
        ]);
        Transaction::factory()->for($user)->recurring('monthly')->create([
            'type' => 'expense', 'description' => 'Gym membership', 'date' => '2026-10-15',
        ]);

        // Projecting occurrences would also hide out-of-range rows after loading them.
        $loaded = [];
        Transaction::retrieved(static function (Transaction $transaction) use (&$loaded): void {
            $loaded[] = $transaction->description;
        });

        Livewire::actingAs($user)->withQueryParams(['search' => 'Gym', 'within' => 'month'])
            ->test(TransactionManager::class)
            ->assertViewHas('transactions', fn ($rows): bool => $rows->pluck('description')->all() === ['Gym membership', 'Gym class']);

        $this->assertEqualsCanonicalizing(['Gym class', 'Gym membership'], $loaded);
    }

    public function test_month_search_preserves_the_query_filters_and_projected_dates_when_switching_range(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        $bill = Transaction::factory()->for($user)->recurring()->create([
            'date' => '2026-10-22', 'description' => 'Gym bill', 'type' => 'expense',
        ]);
        $bill->occurrenceExceptions()->create(['date' => '2026-11-22']);
        $user->transactions()->createMany([
            ['type' => 'expense', 'description' => 'Gym supplies', 'amount' => 15, 'date' => '2026-12-25'],
            ['type' => 'income', 'description' => 'Gym refund', 'amount' => 10, 'date' => '2026-12-01'],
        ]);

        Livewire::actingAs($user)->withQueryParams(['search' => 'Gym', 'within' => 'month', 'type' => 'expense'])
            ->test(TransactionManager::class)
            ->assertSee('2 results · December 2026, including scheduled entries')
            ->assertViewHas('transactions', fn ($rows): bool => $rows->pluck('description')->all() === ['Gym supplies', 'Gym bill'])
            ->call('setPage', 3)->set('searchScope', 'history')
            ->assertSet('paginators.page', 1)->assertSet('search', 'Gym')->assertSet('filterType', 'expense')
            ->assertViewHas('transactions', fn ($rows): bool => $rows->total() === 1 && $rows->first()->date->toDateString() === '2026-10-22')
            ->set('searchScope', 'month')->call('setPage', 2)->dispatch('period-changed', month: 11, year: 2026)
            ->assertSet('paginators.page', 1)
            ->assertViewHas('transactions', fn ($rows): bool => $rows->isEmpty())
            ->call('clearFilters')->assertSet('searchScope', 'history');
    }
}
