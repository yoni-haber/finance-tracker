<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\NetWorth\NetWorthTracker;
use App\Livewire\Reports\ReportsHub;
use App\Models\Category;
use App\Models\NetWorthEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use App\Support\NetWorthSummary;
use App\Support\ReportComparison;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

final class ReportComparisonsTest extends TestCase
{
    use RefreshDatabase;

    public function test_breakdowns_scope_both_the_rows_and_label_to_the_selected_category(): void
    {
        $this->travelTo('2026-12-17 12:00');
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $user->transactions()->createMany([
            ['date' => '2026-12-15', 'type' => 'expense', 'amount' => 12, 'category_id' => $food->id],
            ['date' => '2026-12-16', 'type' => 'expense', 'amount' => 40],
        ]);
        $page = Livewire::actingAs($user)->test(ReportsHub::class);
        $page->call('inspect', 'current', 'spending', $food->id)
            ->assertViewHas('detail', fn ($d): bool => $d['category'] === 'Food' && $d['totals']['spending'] === 1200);
        $page->call('inspect', '0', 'spending')
            ->assertViewHas('detail', fn ($d): bool => $d['category'] === null && $d['totals']['spending'] === 5200);
        $page->call('inspect', 'previous', 'spending', $food->id)
            ->assertViewHas('detail', fn ($d): bool => $d['category'] === 'Uncategorised' && $d['entries']->isEmpty());
    }

    public function test_signed_zero_and_rounded_pennies_and_tenths_agree_with_displayed_figures(): void
    {
        $this->assertSame('£0.00', Money::displayPennies(0, true));
        $this->assertSame('£0.00', Money::displayPennies(0));
        $user = User::factory()->create();
        $rows = $user->transactions()->createMany([
            ['date' => '2026-09-01', 'type' => 'expense', 'amount' => '10.00'],
            ['date' => '2026-10-01', 'type' => 'expense', 'amount' => '10.00'],
            ['date' => '2026-11-01', 'type' => 'expense', 'amount' => '10.01'],
            ['date' => '2026-11-01', 'type' => 'income', 'amount' => '30.00'],
            ['date' => '2026-12-01', 'type' => 'expense', 'amount' => '10.00'],
            ['date' => '2026-12-01', 'type' => 'income', 'amount' => '30.00'],
        ]);
        $summary = ReportComparison::build($rows, CarbonImmutable::parse('2026-12-31'), 'projected', 'month');
        $this->assertSame(1000, $summary['averages'][3]['amount']);
        $this->assertSame(666, $summary['previous']['rate']);
        $this->assertSame(667, $summary['current']['rate']);
    }

    public function test_summary_loads_only_the_latest_pair_for_distinct_months_and_rounds_percentages(): void
    {
        $this->travelTo('2026-12-17 12:00');
        $user = User::factory()->create();
        foreach ([9 => 100, 10 => 150, 11 => 200] as $month => $amount) {
            NetWorthEntry::factory()->for($user)->create(['date' => "2026-$month-01", 'assets' => $amount]);
        }
        $loaded = 0;
        NetWorthEntry::retrieved(static function () use (&$loaded): void {
            $loaded++;
        });
        $summary = NetWorthSummary::forUser($user->id);
        $this->assertSame(2, $loaded);
        $this->assertNotNull($summary['change']);
        $this->assertSame(33.33, $summary['change']['assets']['percent']);
    }

    public function test_actual_comparison_and_category_details_share_a_cutoff_without_truncating_the_chart(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $child = Category::factory()->subcategoryOf($food)->create();
        $user->transactions()->createMany([
            ['date' => '2026-11-16', 'type' => 'expense', 'amount' => 25, 'category_id' => $food->id, 'description' => 'Early shop'],
            ['date' => '2026-11-17', 'type' => 'expense', 'amount' => 45, 'category_id' => $food->id, 'description' => 'Later shop'],
            ['date' => '2026-12-15', 'type' => 'expense', 'amount' => 30, 'category_id' => $child->id, 'description' => 'December shop'],
            ['date' => '2026-12-17', 'type' => 'expense', 'amount' => 10, 'category_id' => $food->id, 'description' => 'Planned shop'],
            ['date' => '2026-12-01', 'type' => 'income', 'amount' => 200],
            ['date' => '2026-11-01', 'type' => 'income', 'amount' => 100],
        ]);
        $page = Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months')
            ->assertSet('comparison.previous.spending', 7000)
            ->assertSet('comparison.current.spending', 4000)
            ->assertSee('Biggest decreases')->assertSee('Food')
            ->set('transactionMode', 'actual')
            ->assertSet('comparison.previous.spending', 2500)
            ->assertSet('comparison.current.spending', 3000)
            ->assertSet('chartData.spending.1', 70.0)
            ->assertSet('comparison.averages.3.amount', 7000)
            ->assertSee('1–16 Nov 2026')->assertSee('1–16 Dec 2026')
            ->assertSee('Biggest increases')->assertSeeText('+10.0 pp')
            ->assertDontSee('Change in savings from previous month');
        $page->call('inspect', 'previous', 'spending', $food->id)->assertDispatched('report-detail-open')
            ->assertSee('Early shop')->assertDontSee('Later shop')->assertDontSee('December shop')
            ->call('inspect', 'current', 'spending', $food->id)
            ->assertSee('December shop')->assertDontSee('Planned shop')
            ->call('inspect', '1', 'spending')->assertSee('Early shop')->assertSee('Later shop')
            ->assertSet('range', '3_months')->assertSet('transactionMode', 'actual');
    }

    public function test_year_comparison_crosses_the_chart_range_and_clamps_february(): void
    {
        $this->travelTo(now()->setDate(2024, 2, 29));
        $user = User::factory()->create();
        $user->transactions()->createMany([
            ['date' => '2023-02-28', 'type' => 'expense', 'amount' => 42, 'description' => 'Last winter'],
            ['date' => '2023-03-01', 'type' => 'expense', 'amount' => 99],
            ['date' => '2024-01-30', 'type' => 'expense', 'amount' => 23],
            ['date' => '2024-02-29', 'type' => 'expense', 'amount' => 15, 'description' => 'Leap day'],
        ]);
        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', 'ytd')
            ->assertSee('Same month last year')->set('compareWith', 'year')
            ->set('transactionMode', 'actual')
            ->assertSet('comparison.previousThrough', '2023-02-28')
            ->assertSet('comparison.previous.spending', 4200)
            ->assertSet('comparison.current.spending', 1500)
            ->assertSet('insights.spending', 3800)
            ->assertSet('categoryChanges.0.change', -2700)
            ->assertSee('Uncategorised')
            ->call('inspect', 'previous', 'spending', Transaction::FILTER_UNCATEGORISED)
            ->assertSee('Last winter')->assertDontSee('Leap day')
            ->set('compareWith', 'invalid')->assertSet('compareWith', 'month');
    }

    public function test_sparse_history_uses_only_completed_months_with_data_and_never_another_users_history(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        Transaction::factory()->create(['date' => '2025-12-01', 'amount' => 900]);
        $user->transactions()->createMany([
            ['date' => '2026-06-30', 'type' => 'expense', 'amount' => '60.01'],
            ['date' => '2026-08-01', 'type' => 'expense', 'amount' => '12.01'],
            ['date' => '2026-09-01', 'type' => 'income', 'amount' => 100],
            ['date' => '2026-11-01', 'type' => 'expense', 'amount' => '10.01'],
            ['date' => '2026-12-01', 'type' => 'expense', 'amount' => 1000],
        ]);
        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months')
            ->assertDontSee('Same month last year')->set('compareWith', 'year')->assertSet('compareWith', 'month')
            ->assertSet('comparison.averages.3.amount', 501)->assertSet('comparison.averages.3.count', 2)
            ->assertSet('comparison.averages.6.amount', 2051)->assertSet('comparison.averages.6.count', 4)
            ->assertSet('comparison.averages.12.amount', 2051)->assertSet('comparison.averages.12.count', 4)
            ->assertSet('chartData.availableMonths', ['Nov 2026', 'Dec 2026'])->assertSee('No entries')
            ->assertSee('2 of 3 months')->assertSee('4 of 12 months')
            ->assertSeeHtml('<strong class="text-finance-negative">£979.49 above</strong>')->assertDontSee('Same month last year');
    }

    public function test_first_month_has_no_fictitious_prior_spending_or_average(): void
    {
        $user = User::factory()->create();
        $user->transactions()->create(['date' => today(), 'type' => 'expense', 'amount' => 30]);
        Livewire::actingAs($user)->test(ReportsHub::class)
            ->assertSet('comparison.previous', null)->assertSet('comparison.averages.12.amount', null)
            ->assertSee('to compare with.')->assertDontSee('Biggest increases')
            ->assertSee('No completed months with data yet.');
    }

    public function test_snapshot_changes_fall_back_to_the_previous_entry_even_outside_the_chart_window(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-05-04', 'assets' => 1000, 'liabilities' => 200, 'net_worth' => 800]);
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-12-04', 'assets' => 1200, 'liabilities' => 150, 'net_worth' => 1050]);
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-12-22']);
        NetWorthEntry::factory()->create(['date' => '2026-12-10']);

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months')
            ->assertSee('4 May 2026')->assertSee('4 Dec 2026')->assertSee('+£200.00')
            ->assertSee('−£50.00')->assertSee('+£250.00')->assertSee('+31.25%');
        foreach ([ReportsHub::class, NetWorthTracker::class] as $page) {
            Livewire::actingAs($user)->test($page)
                ->assertSeeHtml('data-change="assets" class="font-medium tabular-nums text-finance-positive"')
                ->assertSeeHtml('data-change="liabilities" class="font-medium tabular-nums text-finance-positive"')
                ->assertSeeInOrder(['+£200.00', '(+20.00%)', '−£50.00', '(−25.00%)'])
                ->assertSee('+£250.00')->assertSee('+31.25%');
        }
        Livewire::actingAs($user)->test(NetWorthTracker::class)->assertSee('since 4 May 2026');
    }

    public function test_snapshot_changes_prefer_the_last_entry_of_the_previous_month_on_both_pages(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 20));
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-12-10']);
        NetWorthEntry::factory()->for($user)->create(['date' => '2026-12-31', 'assets' => 300, 'liabilities' => 0, 'net_worth' => 300]);
        NetWorthEntry::factory()->for($user)->create(['date' => '2027-01-01', 'assets' => 250, 'liabilities' => 10, 'net_worth' => 240]);
        NetWorthEntry::factory()->for($user)->create(['date' => '2027-01-20', 'assets' => 200, 'liabilities' => 20, 'net_worth' => 180]);

        foreach ([ReportsHub::class, NetWorthTracker::class] as $page) {
            Livewire::actingAs($user)->test($page)
                ->assertSee('since 31 Dec 2026')
                ->assertSee('−£100.00')->assertSee('(−33.33%)')
                ->assertSee('+£20.00')->assertDontSee('(+100.00%)')
                ->assertSee('−£120.00')->assertSee('(−40.00%)');
        }
    }

    public function test_cash_flow_breakdowns_reconcile_in_each_mode_and_exclude_saving_transfers(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        $saving = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        $investment = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_INVESTMENT]);
        $fund = Category::factory()->subcategoryOf($investment)->create();
        $user->transactions()->createMany([
            ['date' => '2026-01-01', 'type' => 'income', 'amount' => 125, 'description' => 'Opening pay'],
            ['date' => '2026-11-04', 'type' => 'expense', 'amount' => 10, 'description' => 'Subscription', 'is_recurring' => true, 'frequency' => 'monthly'],
            ['date' => '2026-12-01', 'type' => 'income', 'amount' => 500, 'description' => 'December pay'],
            ['date' => '2026-12-12', 'type' => 'expense', 'amount' => '40.01', 'category_id' => $fund->id, 'description' => 'Fund purchase'],
            ['date' => '2026-12-13', 'type' => 'expense', 'amount' => 50, 'category_id' => $saving->id, 'description' => 'Savings transfer'],
            ['date' => '2026-12-30', 'type' => 'expense', 'amount' => 15, 'description' => 'Later bill'],
        ]);
        $skipped = $user->transactions()->create(['date' => '2026-11-05', 'type' => 'expense', 'amount' => 20, 'description' => 'Skipped', 'is_recurring' => true, 'frequency' => 'monthly']);
        $skipped->occurrenceExceptions()->create(['date' => '2026-12-05']);
        Transaction::factory()->create(['date' => '2026-12-05', 'description' => 'Other account']);
        $descriptions = static fn (array $expected): Closure => static fn (array $detail): bool => $detail['entries']->pluck('description')->values()->all() === $expected;

        $report = Livewire::actingAs($user)->test(ReportsHub::class);
        $report->assertSet('comparison.current.savings', 43499)
            ->call('inspect', '0', 'savings')
            ->assertViewHas('detail', $descriptions(['Later bill', 'Fund purchase', 'Subscription', 'December pay']))
            ->assertViewHas('detail', fn (array $detail): bool => $detail['totals'] === ['income' => 50000, 'spending' => 2500, 'invested' => 4001, 'savings' => 43499])
            ->assertSee('£434.99')->assertSee('Recurring')->assertDontSee('Savings transfer');
        $report->call('inspect', '0', 'invested')->assertViewHas('detail', $descriptions(['Fund purchase']));
        $report->call('inspect', '0', 'income')->assertViewHas('detail', $descriptions(['December pay']));
        $report->call('inspect', '11', 'income')->assertViewHas('detail', $descriptions(['Opening pay']));
        $report->call('inspect', '10', 'income')->assertSee('No transactions for this figure.');
        $report->set('transactionMode', 'actual')->assertSet('comparison.current.savings', 44999)
            ->call('inspect', '0', 'spending')->assertViewHas('detail', $descriptions(['Subscription']));
        $report->set('transactionMode', 'recorded')->assertSet('comparison.current.savings', 44499)
            ->call('inspect', '0', 'spending')->assertViewHas('detail', $descriptions(['Later bill']))
            ->assertDontSee('Subscription')->assertSee('Recorded entries only');
    }

    public function test_invalid_chart_months_and_metrics_are_rejected(): void
    {
        $user = User::factory()->create();
        foreach ([['12', 'income'], ['-1', 'income'], ['0', 'unknown']] as [$month, $metric]) {
            Livewire::actingAs($user)->test(ReportsHub::class)->call('inspect', $month, $metric)->assertNotFound();
        }
    }

    public function test_summary_distinguishes_a_shortfall_from_positive_savings_in_both_directions(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        $user->transactions()->createMany([
            ['date' => '2026-11-30', 'type' => 'income', 'amount' => 70],
            ['date' => '2026-12-31', 'type' => 'expense', 'amount' => 40],
        ]);
        Livewire::actingAs($user)->test(ReportsHub::class)
            ->assertSeeText('compared with savings of £70.00 in Nov 2026')
            ->assertSet('comparison.current.rate', null);
        $this->travelTo(now()->setDate(2027, 1, 16));
        $user->transactions()->create(['date' => '2027-01-01', 'type' => 'income', 'amount' => 50]);
        Livewire::actingAs($user)->test(ReportsHub::class)
            ->assertSeeText('compared with a shortfall of £40.00 in Dec 2026')
            ->assertSet('comparison.current.rate', 1000);
    }

    public function test_only_the_metric_with_a_zero_base_omits_its_percentage(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        NetWorthEntry::factory()->create(['date' => '2026-11-30']);
        NetWorthEntry::factory()->for($user)->create(['date' => today()->subDay(), 'assets' => 100, 'liabilities' => 100, 'net_worth' => 0]);
        NetWorthEntry::factory()->for($user)->create(['date' => today(), 'assets' => 100, 'liabilities' => 120, 'net_worth' => -20]);
        Livewire::actingAs($user)->test(NetWorthTracker::class)
            ->assertSee('since 15 Dec 2026')
            ->assertViewHas('snapshotChange', fn (array $change): bool => $change['netWorth'] === ['amount' => -2000, 'percent' => null])
            ->assertSeeHtml('data-change="assets" class="font-medium tabular-nums app-muted"')
            ->assertSeeHtml('data-change="liabilities" class="font-medium tabular-nums text-finance-negative"')
            ->assertSee('(0.00%)')->assertSee('(+20.00%)')->assertSee('−£20.00');
    }

    public function test_year_comparison_respects_the_first_day_cutoff_and_falls_back_when_no_entries_qualify(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 1));
        $user = User::factory()->create();
        $user->transactions()->createMany([
            ['date' => '2025-10-02', 'type' => 'expense', 'amount' => 10],
            ['date' => '2026-09-01', 'type' => 'expense', 'amount' => 20],
            ['date' => '2026-10-01', 'type' => 'expense', 'amount' => 50],
        ]);
        Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('compareWith', 'year')->assertSet('comparison.previous.spending', 1000)
            ->set('transactionMode', 'actual')->assertSet('compareWith', 'month')
            ->assertDontSee('Same month last year')
            ->assertSet('comparison.previousLabel', '1 Sep 2026')
            ->assertSet('comparison.currentLabel', '1 Oct 2026')
            ->assertSet('comparison.previous.spending', 2000)
            ->assertSet('categoryChanges.0.change', 3000);
    }

    public function test_complete_average_windows_include_the_boundary_month_and_exclude_this_month(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 30));
        $user = User::factory()->create();
        foreach (range(0, 13) as $offset) {
            $user->transactions()->create(['date' => today()->startOfMonth()->subMonths($offset), 'type' => 'expense', 'amount' => 10 + $offset]);
        }
        Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months')
            ->assertSet('comparison.averages.3', ['count' => 3, 'amount' => 1200])
            ->assertSet('comparison.averages.6', ['count' => 6, 'amount' => 1350])
            ->assertSet('comparison.averages.12', ['count' => 12, 'amount' => 1650])
            ->assertSet('insights.spending', 3300)->assertSeeHtml('<strong class="text-finance-positive">£6.50 below</strong>')
            ->set('transactionMode', 'actual')->assertDontSee('£6.50 below')
            ->assertSet('comparison.previousThrough', '2026-08-30')
            ->assertSet('comparison.currentLabel', 'Sep 2026');
    }

    public function test_monthly_story_distinguishes_costs_from_savings_without_category_bars(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16));
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $travel = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
        $user->transactions()->createMany([
            ['date' => '2026-11-01', 'type' => 'income', 'amount' => 300],
            ['date' => '2026-11-03', 'type' => 'expense', 'amount' => 80, 'category_id' => $travel->id],
            ['date' => '2026-12-01', 'type' => 'income', 'amount' => 400],
            ['date' => '2026-12-03', 'type' => 'expense', 'amount' => 20, 'category_id' => $food->id],
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)
            ->assertSee('projected savings')->assertSee('+£160.00')
            ->assertSee('Savings rate changes are in percentage points (pp).')
            ->assertSeeHtml('text-finance-positive">£60.00 lower</strong>')
            ->assertSeeHtml('text-finance-negative">(+£20.00)</strong>')
            ->assertSeeHtml('text-finance-positive">(−£80.00)</strong>')
            ->assertDontSeeHtml('finance-change-bar')
            ->set('transactionMode', 'actual')->assertSee('saved to date')
            ->set('transactionMode', 'recorded')->assertSee('recorded savings');
    }
}
