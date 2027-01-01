<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\NetWorth\NetWorthTracker;
use App\Models\NetWorthEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class NetWorthTrackerTest extends TestCase
{
    use RefreshDatabase;

    public function test_ledger_confirmation_is_optional_and_bound_to_the_saved_snapshot_date(): void
    {
        $owner = User::factory()->create();
        $form = Livewire::actingAs($owner)->test(NetWorthTracker::class)
            ->assertSee('I’ve recorded all transactions')
            ->assertSet('ledgerConfirmed', false)
            ->set('date', '2024-02-29')
            ->set('assetLines', [['category' => 'Fund', 'amount' => '12.34']])
            ->set('ledgerConfirmed', true)
            ->call('save')->assertHasNoErrors()->assertSet('ledgerConfirmed', false);
        $entry = $owner->netWorthEntries()->sole();
        $this->assertTrue($entry->ledger_confirmed);
        $form->set('date', '2024-03-31')->call('copyPreviousSnapshot')
            ->assertSet('ledgerConfirmed', false)
            ->call('edit', $entry->id)->assertSet('ledgerConfirmed', true)
            ->set('date', '2024-03-01')->assertSet('ledgerConfirmed', false)
            ->call('save')->assertHasNoErrors();
        $this->assertFalse($entry->refresh()->ledger_confirmed);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function summaryColours(): iterable
    {
        yield 'positive' => ['500.00', '100.00', '400.00', 'text-finance-positive'];

        yield 'zero' => ['500.00', '500.00', '0.00', 'text-finance-positive'];

        yield 'negative' => ['100.00', '200.00', '-100.00', 'text-finance-negative'];
    }

    #[TestWith(['Asset'])]
    #[TestWith(['Liability'])]
    public function test_invalid_inline_amount_stays_editable_and_can_be_corrected(string $kind): void
    {
        $property = strtolower($kind) . 'Lines';
        $test = Livewire::actingAs(User::factory()->create())->test(NetWorthTracker::class)
            ->set($property, [['category' => 'Account', 'amount' => '10.00'], ['category' => 'Savings', 'amount' => '5.01']])
            ->call("edit{$kind}Line", 0);

        foreach (['', '-1', '1.001', '10000000000000', 'unknown'] as $invalid) {
            $test->set("{$property}.0.amount", $invalid)->call("save{$kind}Line", 0)
                ->assertHasErrors("{$property}.0.amount")->assertSet("editing{$kind}Index", 0);
            $this->assertSame('5.01', $test->get(strtolower($kind) . 'TotalFormatted'));
        }

        $test->set("{$property}.0.amount", '')
            ->call("edit{$kind}Line", 1)->assertHasErrors("{$property}.0.amount")->assertSet("editing{$kind}Index", 0)
            ->call("remove{$kind}Line", 1)->assertHasErrors("{$property}.0.amount")->assertCount($property, 2);
        $test->set("{$property}.0.amount", '1.2')->call("save{$kind}Line", 0)
            ->assertHasNoErrors()->assertSet("editing{$kind}Index", null)
            ->assertSet("{$property}.0.amount", '1.20')
            ->call("edit{$kind}Line", 1)->set("{$property}.1.amount", '')
            ->call("remove{$kind}Line", 1)->assertCount($property, 1)->assertSet("editing{$kind}Index", null);
    }

    #[DataProvider('summaryColours')]
    public function test_headline_figures_use_the_dashboard_colours_for_assets_liabilities_and_net_worth(string $assets, string $liabilities, string $netWorth, string $colour): void
    {
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create(['date' => today(), 'assets' => $assets, 'liabilities' => $liabilities, 'net_worth' => $netWorth]);
        Livewire::actingAs($user)->test(NetWorthTracker::class)
            ->assertSeeHtml('tabular-nums ' . $colour . '">' . \App\Support\Money::format($netWorth))
            ->assertSeeHtml('tabular-nums text-finance-positive sm:text-2xl">' . \App\Support\Money::format($assets))
            ->assertSeeHtml('tabular-nums text-finance-negative sm:text-2xl">' . \App\Support\Money::format($liabilities));
    }

    public function test_missing_current_snapshot_keeps_headline_placeholders_neutral(): void
    {
        $user = User::factory()->create();
        NetWorthEntry::factory()->create(['date' => today()]);
        NetWorthEntry::factory()->for($user)->create(['date' => today()->addDay()]);
        $testable = Livewire::actingAs($user)->test(NetWorthTracker::class)
            ->assertSeeHtml('tabular-nums app-muted">—')->assertSee('No snapshot through today');
        $headline = explode('</section>', $testable->html(), 2)[0];
        $this->assertStringNotContainsString('text-finance-positive', $headline);
        $this->assertStringNotContainsString('text-finance-negative', $headline);
        $this->assertStringNotContainsString('data-finance=', $headline);
        $this->assertNull($testable->viewData('latestEntry'));
    }

    public function test_future_snapshot_is_visible_in_history_but_not_headline(): void
    {
        \Carbon\Carbon::setTestNow('2026-09-27');
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-09-20', 'net_worth' => '100.00']);
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-10-20', 'net_worth' => '900.00']);

        Livewire::actingAs($user)->test(NetWorthTracker::class)
            ->assertViewHas('latestEntry', fn ($entry): bool => $entry->date->toDateString() === '2026-09-20')
            ->assertSeeHtmlInOrder(['Latest snapshot · 20 Sep 2026', 'Latest net worth', 'Assets', 'Liabilities', 'Snapshot history'])
            ->assertDontSee('As of 20 Sep 2026')
            ->assertDontSee('Latest snapshot:')
            ->assertSee('20 Oct 2026')
            ->assertDontSee('future-dated snapshot');
    }

    public function test_future_snapshot_date_is_rejected_when_creating_or_editing(): void
    {
        \Carbon\Carbon::setTestNow('2026-09-27');
        $user = User::factory()->create();
        $entry = NetWorthEntry::factory()->for($user)->create(['date' => '2026-09-20']);

        Livewire::actingAs($user)->test(NetWorthTracker::class)
            ->set('date', '2026-09-28')
            ->call('save')
            ->assertHasErrors(['date']);

        Livewire::actingAs($user)->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->set('date', '2026-09-28')
            ->call('save')
            ->assertHasErrors(['date']);

        $freshEntry = $entry->fresh();
        $this->assertNotNull($freshEntry);
        $this->assertSame('2026-09-20', $freshEntry->date->toDateString());
    }

    public function test_saves_entry_and_line_items_transactionally(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-05-10')
            ->set('assetLines', [
                ['category' => 'Cash', 'amount' => '150.00'],
            ])
            ->set('liabilityLines', [
                ['category' => 'Credit Card', 'amount' => '40.00'],
            ])
            ->call('save')
            ->assertHasNoErrors();

        /** @var null|NetWorthEntry $entry */
        $entry = NetWorthEntry::first();

        $this->assertInstanceOf(NetWorthEntry::class, $entry);
        $this->assertEquals('2024-05-10', $entry->date->toDateString());
        $this->assertSame('150.00', $entry->assets);
        $this->assertSame('40.00', $entry->liabilities);
        $this->assertSame('110.00', $entry->net_worth);

        $this->assertDatabaseHas('net_worth_line_items', [
            'net_worth_entry_id' => $entry->id,
            'type' => 'asset',
            'category' => 'Cash',
            'amount' => 150,
        ]);

        $this->assertDatabaseHas('net_worth_line_items', [
            'net_worth_entry_id' => $entry->id,
            'type' => 'liability',
            'category' => 'Credit Card',
            'amount' => 40,
        ]);
    }

    public function test_save_fails_validation_when_date_is_missing(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '')
            ->set('assetLines', [['category' => 'Cash', 'amount' => '100.00']])
            ->set('liabilityLines', [])
            ->call('save')
            ->assertHasErrors(['date']);
    }

    public function test_new_snapshot_preserves_existing_lines_on_the_same_date(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-06-15')
            ->set('assetLines', [['category' => 'Savings', 'amount' => '1000.00']])
            ->set('liabilityLines', [['category' => 'Old Loan', 'amount' => '100.00']])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('net_worth_entries', 1);
        $firstEntryId = NetWorthEntry::first()?->id;

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-06-15')
            ->set('assetLines', [['category' => 'Savings', 'amount' => '2000.00']])
            ->set('liabilityLines', [['category' => 'Loan', 'amount' => '500.00']])
            ->call('save')
            ->assertHasErrors('save')->assertSet('conflictingEntryId', $firstEntryId)->assertSee('Edit existing snapshot');

        $this->assertDatabaseCount('net_worth_entries', 1);
        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::first();
        $this->assertDatabaseHas('net_worth_line_items', ['category' => 'Old Loan']);
        $this->assertSame($firstEntryId, $entry->id);
        $this->assertSame('1000.00', $entry->assets);
        $this->assertSame('100.00', $entry->liabilities);
        $this->assertSame('900.00', $entry->net_worth);
    }

    public function test_save_adds_error_when_entry_id_not_found(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('entryId', 9999)
            ->set('date', '2024-06-20')
            ->set('assetLines', [['category' => 'Cash', 'amount' => '500.00']])
            ->set('liabilityLines', [['category' => 'None', 'amount' => '0.00']])
            ->call('save')
            ->assertHasErrors(['save']);

        $this->assertDatabaseCount('net_worth_entries', 0);
    }

    public function test_save_updates_existing_entry_when_entry_id_is_set(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-07-01',
            'assets' => '1000.00',
            'liabilities' => '200.00',
            'net_worth' => '800.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('entryId', $entry->id)
            ->set('date', '2024-07-01')
            ->set('assetLines', [['category' => 'Portfolio', 'amount' => '3000.00']])
            ->set('liabilityLines', [['category' => 'Car Loan', 'amount' => '1000.00']])
            ->call('save')
            ->assertHasNoErrors();

        /** @var NetWorthEntry $updated */
        $updated = $entry->fresh();
        $this->assertSame('3000.00', $updated->assets);
        $this->assertSame('1000.00', $updated->liabilities);
        $this->assertSame('2000.00', $updated->net_worth);
    }

    public function test_edit_loads_entry_with_line_items_into_component_properties(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-08-10',
            'assets' => '5000.00',
            'liabilities' => '2000.00',
            'net_worth' => '3000.00',
        ]);

        $entry->lineItems()->createMany([
            ['user_id' => $user->id, 'type' => 'asset', 'category' => 'Stocks', 'amount' => '5000.00'],
            ['user_id' => $user->id, 'type' => 'liability', 'category' => 'Mortgage', 'amount' => '2000.00'],
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->assertSet('entryId', $entry->id)
            ->assertSet('date', '2024-08-10')
            ->assertSet('assetLines', [['category' => 'Stocks', 'amount' => '5000.00']])
            ->assertSet('liabilityLines', [['category' => 'Mortgage', 'amount' => '2000.00']]);
    }

    public function test_edit_falls_back_to_assets_liabilities_headers_when_no_line_items(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create([
            'assets' => '2500.00',
            'liabilities' => '750.00',
            'net_worth' => '1750.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->assertSet('assetLines', [['category' => 'Assets', 'amount' => '2500.00']])
            ->assertSet('liabilityLines', [['category' => 'Liabilities', 'amount' => '750.00']]);
    }

    public function test_edit_returns_404_for_another_users_entry(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($otherUser)->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->assertStatus(404);
    }

    public function test_copy_uses_the_closest_earlier_snapshot_and_saves_an_independent_entry(): void
    {
        $user = User::factory()->create();

        $older = NetWorthEntry::factory()->for($user)->create(['date' => '2024-05-01']);
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        NetWorthEntry::factory()->for($user)->create(['date' => '2024-08-01']);

        $older->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Old Cash', 'amount' => '10.00',
        ]);
        $source->lineItems()->createMany([
            ['user_id' => $user->id, 'type' => 'asset', 'category' => 'Cash', 'amount' => '150.25'],
            ['user_id' => $user->id, 'type' => 'liability', 'category' => 'Loan', 'amount' => '40.10'],
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->assertHasNoErrors()
            ->assertSet('entryId', null)
            ->assertSet('copiedFromDate', '2024-06-01')
            ->assertSet('assetLines', [['category' => 'Cash', 'amount' => '150.25']])
            ->assertSet('liabilityLines', [['category' => 'Loan', 'amount' => '40.10']])
            ->assertSet('calculatedNetWorth', '110.15');

        $this->assertDatabaseCount('net_worth_entries', 3);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->set('assetLines.0.amount', '175.25')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('net_worth_entries', 4);
        $copied = NetWorthEntry::where('user_id', $user->id)->whereDate('date', '2024-07-01')->firstOrFail();
        $this->assertNotSame($source->id, $copied->id);
        $this->assertSame('135.15', $copied->net_worth);
        $this->assertDatabaseHas('net_worth_line_items', [
            'net_worth_entry_id' => $copied->id, 'category' => 'Cash', 'amount' => '175.25',
        ]);
        $this->assertDatabaseHas('net_worth_line_items', [
            'net_worth_entry_id' => $source->id, 'category' => 'Cash', 'amount' => '150.25',
        ]);
    }

    public function test_copy_ignores_other_users_snapshots_and_keeps_the_draft_when_none_is_available(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        NetWorthEntry::factory()->for($otherUser)->create(['date' => '2024-06-01']);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->set('assetLines', [['category' => 'Cash', 'amount' => '20.00']])
            ->call('copyPreviousSnapshot')
            ->assertHasErrors(['copy'])
            ->assertSet('assetLines', [['category' => 'Cash', 'amount' => '20.00']])
            ->assertSet('copiedFromDate', null);
    }

    public function test_copy_uses_snapshot_totals_when_the_source_has_no_line_items(): void
    {
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-06-01', 'assets' => '2500.00', 'liabilities' => '750.00', 'net_worth' => '1750.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->assertSet('assetLines', [['category' => 'Assets', 'amount' => '2500.00']])
            ->assertSet('liabilityLines', [['category' => 'Liabilities', 'amount' => '750.00']]);
    }

    public function test_copy_does_nothing_while_editing_an_existing_snapshot(): void
    {
        $user = User::factory()->create();
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        $editing = NetWorthEntry::factory()->for($user)->create(['date' => '2024-07-01']);
        $source->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Old Cash', 'amount' => '100.00',
        ]);
        $editing->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Current Cash', 'amount' => '200.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $editing->id)
            ->call('copyPreviousSnapshot')
            ->assertSet('entryId', $editing->id)
            ->assertSet('assetLines', [['category' => 'Current Cash', 'amount' => '200.00']])
            ->assertSet('copiedFromDate', null);
    }

    public function test_successful_copy_clears_a_previous_copy_error(): void
    {
        $user = User::factory()->create();
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        $source->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Cash', 'amount' => '100.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-05-01')
            ->call('copyPreviousSnapshot')
            ->assertHasErrors(['copy'])
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->assertHasNoErrors()
            ->assertSet('copiedFromDate', '2024-06-01');
    }

    public function test_successful_copy_clears_a_previous_save_error(): void
    {
        $user = User::factory()->create();
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        NetWorthEntry::factory()->for($user)->create(['date' => '2024-07-01']);
        $source->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Cash', 'amount' => '100.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->call('save')
            ->assertHasErrors(['save'])
            ->set('date', '2024-08-01')
            ->call('copyPreviousSnapshot')
            ->assertHasNoErrors()
            ->assertSet('copiedFromDate', '2024-07-01');
    }

    public function test_copied_draft_cannot_replace_an_existing_snapshot_on_the_target_date(): void
    {
        $user = User::factory()->create();
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        $target = NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-07-01', 'assets' => '999.00', 'liabilities' => '0.00', 'net_worth' => '999.00',
        ]);
        $source->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Cash', 'amount' => '100.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->call('save')
            ->assertHasErrors(['save'])
            ->assertNotDispatched('close-networth-modal');

        $this->assertDatabaseCount('net_worth_entries', 2);
        $this->assertSame('999.00', $target->fresh()?->assets);
    }

    public function test_copied_draft_requires_a_later_date_and_resets_when_starting_a_new_snapshot(): void
    {
        $user = User::factory()->create();
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        $source->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Cash', 'amount' => '100.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->set('date', '2024-05-01')
            ->call('save')
            ->assertHasErrors(['save'])
            ->call('openModal')
            ->assertSet('copiedFromDate', null)
            ->assertSet('assetLines', []);

        $this->assertDatabaseCount('net_worth_entries', 1);
    }

    public function test_copied_draft_rejects_the_source_date_with_the_date_order_error(): void
    {
        $user = User::factory()->create();
        $source = NetWorthEntry::factory()->for($user)->create(['date' => '2024-06-01']);
        $source->lineItems()->create([
            'user_id' => $user->id, 'type' => 'asset', 'category' => 'Cash', 'amount' => '100.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-07-01')
            ->call('copyPreviousSnapshot')
            ->set('date', '2024-06-01')
            ->call('save')
            ->assertHasErrors(['save'])
            ->assertSee('Choose a date after the snapshot you copied.')
            ->assertNotDispatched('close-networth-modal');

        $this->assertDatabaseCount('net_worth_entries', 1);
        $this->assertSame('100.00', $source->lineItems()->firstOrFail()->amount);
    }

    public function test_delete_removes_own_entry_and_flashes_message(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('confirmDelete', $entry->id)
            ->assertSet('deletingEntryId', $entry->id)
            ->assertDispatched('open-delete-networth-modal')
            ->call('delete')
            ->assertDispatched('close-delete-networth-modal')
            ->assertSee('Net worth entry removed.');

        $this->assertDatabaseMissing('net_worth_entries', ['id' => $entry->id]);
    }

    public function test_delete_without_a_selected_entry_does_nothing(): void
    {
        $user = User::factory()->create();
        $entry = NetWorthEntry::factory()->for($user)->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('delete')
            ->assertSet('deletingEntryId', null)
            ->assertNotDispatched('close-delete-networth-modal')
            ->assertDontSee('Net worth entry removed.');

        $this->assertDatabaseHas('net_worth_entries', ['id' => $entry->id]);
    }

    public function test_delete_confirmation_rejects_another_users_entry(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($otherUser)->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('confirmDelete', $entry->id)
            ->assertStatus(404);

        $this->assertDatabaseHas('net_worth_entries', ['id' => $entry->id]);
    }

    public function test_add_asset_line_empty_category_adds_error_and_does_not_append_line(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('newAssetCategory', '')
            ->set('newAssetAmount', '100.00')
            ->call('addAssetLine')
            ->assertHasErrors(['newAssetCategory'])
            ->assertSet('assetLines', []);
    }

    public function test_add_asset_line_valid_input_appends_line_and_resets_inputs(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('newAssetCategory', 'Savings Account')
            ->set('newAssetAmount', '1234.56')
            ->call('addAssetLine')
            ->assertHasNoErrors()
            ->assertSet('assetLines', [['category' => 'Savings Account', 'amount' => '1234.56']])
            ->assertSet('newAssetCategory', '')
            ->assertSet('newAssetAmount', '');
    }

    public function test_add_asset_line_trims_category_name(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('newAssetCategory', '  Savings Account  ')
            ->set('newAssetAmount', '10.00')
            ->call('addAssetLine')
            ->assertSet('assetLines', [['category' => 'Savings Account', 'amount' => '10.00']]);
    }

    public function test_add_liability_line_empty_category_adds_error(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('newLiabilityCategory', '')
            ->set('newLiabilityAmount', '500.00')
            ->call('addLiabilityLine')
            ->assertHasErrors(['newLiabilityCategory'])
            ->assertSet('liabilityLines', []);
    }

    public function test_add_liability_line_valid_input_appends_line_and_resets_inputs(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('newLiabilityCategory', 'Student Loan')
            ->set('newLiabilityAmount', '25000.00')
            ->call('addLiabilityLine')
            ->assertHasNoErrors()
            ->assertSet('liabilityLines', [['category' => 'Student Loan', 'amount' => '25000.00']])
            ->assertSet('newLiabilityCategory', '')
            ->assertSet('newLiabilityAmount', '');
    }

    public function test_add_liability_line_trims_category_name(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('newLiabilityCategory', '  Student Loan  ')
            ->set('newLiabilityAmount', '10.00')
            ->call('addLiabilityLine')
            ->assertSet('liabilityLines', [['category' => 'Student Loan', 'amount' => '10.00']]);
    }

    public function test_remove_asset_line_removes_correct_index_and_reindexes(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [
                ['category' => 'Checking', 'amount' => '500.00'],
                ['category' => 'Savings', 'amount' => '1000.00'],
                ['category' => 'Stocks', 'amount' => '3000.00'],
            ])
            ->call('removeAssetLine', 1)
            ->assertSet('assetLines', [
                ['category' => 'Checking', 'amount' => '500.00'],
                ['category' => 'Stocks', 'amount' => '3000.00'],
            ])
            ->assertSet('editingAssetIndex', null);
    }

    public function test_remove_liability_line_removes_correct_index_and_reindexes(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('liabilityLines', [
                ['category' => 'Credit Card', 'amount' => '1000.00'],
                ['category' => 'Car Loan', 'amount' => '5000.00'],
            ])
            ->call('removeLiabilityLine', 0)
            ->assertSet('liabilityLines', [
                ['category' => 'Car Loan', 'amount' => '5000.00'],
            ])
            ->assertSet('editingLiabilityIndex', null);
    }

    public function test_edit_asset_line_sets_editing_asset_index(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [
                ['category' => 'Cash', 'amount' => '100.00'],
                ['category' => 'Bonds', 'amount' => '200.00'],
            ])
            ->call('editAssetLine', 1)
            ->assertSet('editingAssetIndex', 1);
    }

    public function test_save_asset_line_formats_amount_to_two_decimal_places_and_clears_editing_index(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [['category' => 'Property', 'amount' => '250000']])
            ->call('editAssetLine', 0)
            ->call('saveAssetLine', 0)
            ->assertSet('editingAssetIndex', null);

        $this->assertSame('250000.00', $testable->get('assetLines')[0]['amount']);
    }

    public function test_edit_liability_line_sets_index_and_save_formats_amount(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('liabilityLines', [['category' => 'Mortgage', 'amount' => '150000']])
            ->call('editLiabilityLine', 0)
            ->assertSet('editingLiabilityIndex', 0)
            ->call('saveLiabilityLine', 0)
            ->assertSet('editingLiabilityIndex', null);

        $this->assertSame('150000.00', $testable->get('liabilityLines')[0]['amount']);
    }

    public function test_save_asset_line_does_nothing_when_index_does_not_exist(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [['category' => 'Cash', 'amount' => '100.00']])
            ->call('saveAssetLine', 99); // index 99 does not exist

        // Array must remain untouched
        $this->assertSame(
            [['category' => 'Cash', 'amount' => '100.00']],
            $testable->get('assetLines'),
        );
        // editingAssetIndex is still cleared by saveAssetLine
        $testable->assertSet('editingAssetIndex', null);
    }

    public function test_save_liability_line_does_nothing_when_index_does_not_exist(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('liabilityLines', [['category' => 'Loan', 'amount' => '500.00']])
            ->call('saveLiabilityLine', 99); // index 99 does not exist

        $this->assertSame(
            [['category' => 'Loan', 'amount' => '500.00']],
            $testable->get('liabilityLines'),
        );
        $testable->assertSet('editingLiabilityIndex', null);
    }

    public function test_calculated_net_worth_is_positive_when_assets_exceed_liabilities(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [['category' => 'Cash', 'amount' => '5000.00']])
            ->set('liabilityLines', [['category' => 'Debt', 'amount' => '2000.00']]);

        $this->assertSame('3,000.00', $testable->get('calculatedNetWorth'));
        $this->assertSame(300000, $testable->get('calculatedNetWorthValue'));
    }

    public function test_calculated_net_worth_style_returns_emerald_when_positive_and_rose_when_negative(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [['category' => 'Cash', 'amount' => '1000.00']])
            ->set('liabilityLines', [['category' => 'Debt', 'amount' => '500.00']]);

        $this->assertStringContainsString('emerald', (string) $testable->get('calculatedNetWorthStyle'));

        $negative = Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('assetLines', [['category' => 'Cash', 'amount' => '500.00']])
            ->set('liabilityLines', [['category' => 'Debt', 'amount' => '1000.00']]);

        $this->assertStringContainsString('rose', (string) $negative->get('calculatedNetWorthStyle'));
    }

    public function test_reset_form_clears_all_fields_to_defaults(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('entryId', $entry->id)
            ->set('assetLines', [['category' => 'X', 'amount' => '1.00']])
            ->set('liabilityLines', [['category' => 'Y', 'amount' => '2.00']])
            ->set('newAssetCategory', 'Test Asset')
            ->set('newAssetAmount', '999.00')
            ->set('newLiabilityCategory', 'Test Liability')
            ->set('newLiabilityAmount', '888.00')
            ->set('editingAssetIndex', 0)
            ->set('editingLiabilityIndex', 0)
            ->call('resetForm')
            ->assertSet('entryId', null)
            ->assertSet('assetLines', [])
            ->assertSet('liabilityLines', [])
            ->assertSet('newAssetCategory', '')
            ->assertSet('newAssetAmount', '')
            ->assertSet('newLiabilityCategory', '')
            ->assertSet('newLiabilityAmount', '')
            ->assertSet('editingAssetIndex', null)
            ->assertSet('editingLiabilityIndex', null);
    }

    public function test_open_modal_dispatches_open_networth_modal_event(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('openModal')
            ->assertDispatched('open-networth-modal');
    }

    public function test_open_modal_resets_form_state(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-06-01',
            'assets' => '1000.00',
            'liabilities' => '500.00',
            'net_worth' => '500.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->assertSet('entryId', $entry->id)
            ->call('openModal')
            ->assertSet('entryId', null)
            ->assertSet('assetLines', [])
            ->assertSet('liabilityLines', []);
    }

    public function test_edit_dispatches_open_networth_modal_event(): void
    {
        $user = User::factory()->create();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::factory()->for($user)->create([
            'assets' => '2000.00',
            'liabilities' => '500.00',
            'net_worth' => '1500.00',
        ]);

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->assertDispatched('open-networth-modal');
    }

    public function test_save_dispatches_close_networth_modal_event_on_success(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-05-01')
            ->set('assetLines', [['category' => 'Cash', 'amount' => '1000.00']])
            ->set('liabilityLines', [['category' => 'Loan', 'amount' => '200.00']])
            ->call('save')
            ->assertDispatched('close-networth-modal');
    }

    public function test_save_returns_history_to_first_page(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('gotoPage', 2)
            ->assertSet('paginators.page', 2)
            ->set('date', '2024-05-01')
            ->set('assetLines', [['category' => 'Cash', 'amount' => '1000.00']])
            ->set('liabilityLines', [])
            ->call('save')
            ->assertSet('paginators.page', 1);
    }

    public function test_delete_returns_history_to_first_page(): void
    {
        $user = User::factory()->create();
        $entry = NetWorthEntry::factory()->for($user)->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('gotoPage', 2)
            ->assertSet('paginators.page', 2)
            ->call('confirmDelete', $entry->id)
            ->call('delete')
            ->assertSet('paginators.page', 1);
    }

    public function test_save_does_not_dispatch_close_networth_modal_event_when_validation_fails(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '')
            ->set('assetLines', [['category' => 'Cash', 'amount' => '1000.00']])
            ->set('liabilityLines', [])
            ->call('save')
            ->assertNotDispatched('close-networth-modal');
    }

    public function test_sync_line_items_replaces_old_lines_when_saving_same_date(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-09-01')
            ->set('assetLines', [['category' => 'Old Savings', 'amount' => '5000.00']])
            ->set('liabilityLines', [['category' => 'Old Loan', 'amount' => '500.00']])
            ->call('save')
            ->assertHasNoErrors();

        /** @var NetWorthEntry $entry */
        $entry = NetWorthEntry::where('user_id', $user->id)->first();
        $this->assertCount(1, $entry->lineItems()->where('type', 'asset')->get());

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->call('edit', $entry->id)
            ->set('assetLines', [
                ['category' => 'Checking', 'amount' => '2000.00'],
                ['category' => 'Bonds', 'amount' => '3000.00'],
            ])
            ->set('liabilityLines', [['category' => 'Car Loan', 'amount' => '1000.00']])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('net_worth_entries', 1);
        $freshEntry = $entry->fresh();
        $this->assertInstanceOf(NetWorthEntry::class, $freshEntry);
        $this->assertCount(2, $freshEntry->lineItems()->where('type', 'asset')->get());
        $this->assertCount(1, $freshEntry->lineItems()->where('type', 'liability')->get());
        $this->assertDatabaseMissing('net_worth_line_items', ['category' => 'Old Savings']);
        $this->assertDatabaseHas('net_worth_line_items', ['category' => 'Checking']);
    }

    public function test_totals_decimal_strings_without_float_drift(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(NetWorthTracker::class)
            ->set('date', '2024-10-01')
            ->set('assetLines', [
                ['category' => 'Coin', 'amount' => '0.10'],
                ['category' => 'Interest', 'amount' => '0.20'],
            ])
            ->set('liabilityLines', [['category' => 'Fee', 'amount' => '0.01']])
            ->assertSet('calculatedNetWorth', '0.29')
            ->assertSet('calculatedNetWorthValue', 29)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('net_worth_entries', [
            'user_id' => $user->id,
            'assets' => '0.30',
            'liabilities' => '0.01',
            'net_worth' => '0.29',
        ]);
    }

    public function test_history_is_paginated_at_twenty_five_entries(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 26) as $day) {
            NetWorthEntry::factory()->for($user)->create([
                'date' => sprintf('2024-01-%02d', $day),
            ]);
        }

        $testable = Livewire::actingAs($user)->test(NetWorthTracker::class);

        $testable->assertViewHas('entries', fn ($entries): bool => $entries->count() === 25);

        $testable
            ->assertSee('26 Jan 2024')
            ->assertDontSeeHtml('>1 Jan 2024<')
            ->call('gotoPage', 2)
            ->assertSeeHtml('>1 Jan 2024<');
    }
}
