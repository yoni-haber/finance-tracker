<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mcp\Reports\FinanceReports;
use App\Mcp\Reports\Ledger;
use App\Models\BankStatementImport;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PlannedPayments;
use App\Support\TransactionReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LengthException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class FinanceMcpReportsTest extends TestCase
{
    use RefreshDatabase;

    private const array JUNE = ['start' => '2026-06-01', 'end' => '2026-06-08'];

    private User $owner;

    private FinanceReports $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->reports = new FinanceReports($this->owner, CarbonImmutable::parse('2026-06-08 00:15', 'Europe/London'));
    }

    /** @param array<string, mixed> $attributes */
    private function expense(string $date, int $amount, array $attributes = []): Transaction
    {
        return $this->owner->transactions()->create($attributes + [
            'type' => 'expense', 'date' => $date, 'amount' => $amount,
        ]);
    }

    public function test_freshness_is_specific_to_the_owner_and_london_reporting_day(): void
    {
        $this->expense('2026-06-02', 4);
        $this->expense('2026-06-09', 7);
        Transaction::factory()->for(User::factory())->create(['date' => '2026-06-08']);
        BankStatementImport::factory()->for($this->owner)->parsed()->create();
        BankStatementImport::factory()->for($this->owner)->committed()->create();
        BankStatementImport::factory()->create();
        $result = $this->reports->run('financial_overview', []);
        $this->assertSame('2026-06-08T00:15:00+01:00', $result['generated_at']);
        $this->assertSame('2026-06-02', $result['latest_recorded_date']);
        $this->assertSame(1, $result['pending_imports']);
        $this->assertSame('2026-06-08', $result['data']['as_of']);
        $this->assertArrayNotHasKey('freshness', $result['data']);
        $historical = $this->reports->run('cash_flow', ['start' => '2025-01-01', 'end' => '2025-01-31']);
        $this->assertSame('2026-06-02', $historical['latest_recorded_date']);
        $this->assertSame(['available cash', 'live account balances', 'portfolio performance', 'asset allocation'], $result['data']['unavailable']);
    }

    public function test_monthly_review_uses_the_full_leap_month_and_stops_at_its_closing_snapshot(): void
    {
        $reports = new FinanceReports($this->owner, CarbonImmutable::parse('2024-03-01 12:00', 'Europe/London'));
        $category = Category::factory()->for($this->owner)->expense()->create(['name' => 'Food']);
        $this->expense('2023-02-01', 9);
        $this->expense('2024-01-31', 8);
        $this->expense('2024-02-01', 11, ['category_id' => $category->id]);
        $this->expense('2024-02-29', 12, ['category_id' => $category->id]);
        $this->expense('2024-03-01', 5000);
        $this->owner->budgets()->create(['month' => 2, 'year' => 2024, 'category_id' => $category->id, 'amount' => 20]);
        foreach (['2024-01-31' => 80, '2024-02-29' => 101, '2024-03-01' => 800] as $date => $assets) {
            $this->owner->netWorthEntries()->create([
                'date' => $date, 'assets' => $assets, 'liabilities' => 10, 'net_worth' => $assets - 10,
                'ledger_confirmed' => true,
            ]);
        }
        $result = $reports->run('monthly_review', []);
        $this->assertSame('2024-02-29', $result['latest_recorded_date']);
        $data = $result['data'];
        $this->assertSame(['as_of' => '2024-02-29', 'confirmed_through' => '2024-02-29', 'status' => 'confirmed'], $data['freshness']);
        $this->assertSame('2024-02-01', $data['start']);
        $this->assertSame('2024-02-29', $data['end']);
        $this->assertSame(2300, $data['cash_flow']['totals']['spending']);
        $this->assertSame(['Food'], array_column($data['cash_flow']['categories'], 'category'));
        $this->assertSame(300, $data['budgets'][0]['over']);
        $this->assertSame('full months', $data['trends']['comparison']);
        $this->assertSame(800, $data['trends']['month']['previous']['spending']);
        $this->assertSame(900, $data['trends']['year']['previous']['spending']);
        $this->assertSame(['count' => 1, 'amount' => 800], $data['trends']['spending_averages'][6]);
        $this->assertTrue($data['has_month_end_snapshot']);
        $this->assertSame('2024-02-29', $data['position']['snapshot']['as_of']);
        $this->assertSame(9100, $data['position']['snapshot']['net_worth']);
        $this->assertSame(2100, $data['position']['change']['netWorth']['amount']);
    }

    public function test_january_review_does_not_treat_a_late_snapshot_or_a_new_year_transaction_as_december_activity(): void
    {
        $reports = new FinanceReports($this->owner, CarbonImmutable::parse('2027-01-31 12:00', 'Europe/London'));
        $this->expense('2027-01-01', 42);
        $this->owner->netWorthEntries()->create(['date' => '2026-12-28', 'assets' => 10, 'liabilities' => 2, 'net_worth' => 8]);
        $this->owner->netWorthEntries()->create(['date' => '2027-01-01', 'assets' => 10, 'liabilities' => 2, 'net_worth' => 8, 'ledger_confirmed' => true]);
        BankStatementImport::factory()->for($this->owner)->parsed()->create();
        $result = $reports->run('monthly_review', []);
        $this->assertNull($result['latest_recorded_date']);
        $this->assertSame(1, $result['pending_imports']);
        $data = $result['data'];
        $this->assertSame(['as_of' => '2026-12-31', 'confirmed_through' => null, 'status' => 'unknown'], $data['freshness']);
        $this->assertSame('2026-12-01', $data['start']);
        $this->assertSame('2026-12-31', $data['end']);
        $this->assertNull($data['cash_flow']['totals']);
        $this->assertNull($data['trends']['current']);
        $this->assertSame([], $data['budgets']);
        $this->assertFalse($data['has_month_end_snapshot']);
        $this->assertSame('2026-12-28', $data['position']['snapshot']['as_of']);
    }

    #[TestWith(['2026-06-08', 'recent'])]
    #[TestWith(['2026-06-06', 'recent'])]
    #[TestWith(['2026-06-05', 'possibly_incomplete'])]
    #[TestWith(['2026-06-03', 'possibly_incomplete'])]
    #[TestWith(['2026-06-02', 'stale'])]
    public function test_weekly_freshness_thresholds_use_recorded_dates_and_ignore_future_rows(string $date, string $expected): void
    {
        $this->expense($date, 5);
        $this->expense('2026-06-09', 3);
        $this->owner->netWorthEntries()->create(['date' => '2026-05-31', 'assets' => 1, 'liabilities' => 0, 'net_worth' => 1, 'ledger_confirmed' => true]);
        $review = $this->reports->run('weekly_review', []);
        $this->assertSame($date, $review['latest_recorded_date']);
        $this->assertSame(['as_of' => '2026-06-08', 'confirmed_through' => '2026-05-31', 'status' => $expected], $review['data']['freshness']);
    }

    public function test_recent_confirmation_outweighs_an_old_transaction_without_claiming_today_is_complete(): void
    {
        $this->expense('2026-05-10', 6);
        $this->owner->netWorthEntries()->create(['date' => '2026-06-06', 'assets' => 9, 'liabilities' => 0, 'net_worth' => 9, 'ledger_confirmed' => true]);
        $this->owner->netWorthEntries()->create(['date' => '2026-06-08', 'assets' => 12, 'liabilities' => 0, 'net_worth' => 12]);
        $report = $this->reports->run('weekly_review', []);
        $this->assertSame('2026-05-10', $report['latest_recorded_date']);
        $this->assertSame(['as_of' => '2026-06-08', 'confirmed_through' => '2026-06-06', 'status' => 'recent'], $report['data']['freshness']);
    }

    public function test_weekly_review_distinguishes_zero_spending_from_no_activity_at_a_month_boundary(): void
    {
        $this->owner->transactions()->create(['date' => '2026-05-31', 'amount' => 2000, 'type' => 'income']);
        $this->expense('2026-06-02', 25);
        $reports = new FinanceReports($this->owner, CarbonImmutable::parse('2026-06-01 09:00', 'Europe/London'));
        $data = $reports->run('weekly_review', [])['data'];
        $this->assertSame(0, $data['last_week']['spending']);
        $this->assertNull($data['prior_week']['spending']);
        $this->assertNull($data['spending_change']);
        $this->assertNull($data['largest_spending_changes']);
        $this->assertSame(2500, $data['upcoming']['ledger_spending']);
    }

    public function test_manual_confirmation_covers_a_quiet_month_without_manufacturing_zero_totals(): void
    {
        $this->expense('2026-04-15', 7);
        $this->owner->netWorthEntries()->create(['date' => '2026-05-31', 'assets' => 10, 'liabilities' => 0, 'net_worth' => 10, 'ledger_confirmed' => true]);
        $data = $this->reports->run('monthly_review', [])['data'];
        $this->assertSame('confirmed', $data['freshness']['status']);
        $this->assertNull($data['cash_flow']['totals']);
        $this->assertNull($this->reports->run('weekly_review', [])['data']['last_week']['spending']);
    }

    public function test_new_year_check_in_is_limited_to_two_closed_weeks_and_a_separate_seven_day_outlook(): void
    {
        $reports = new FinanceReports($this->owner, CarbonImmutable::parse('2027-01-01 09:00', 'Europe/London'));
        $this->expense('2026-12-13', 1000);
        $this->expense('2026-12-14', 70);
        $this->expense('2026-12-20', 5);
        $this->expense('2026-12-21', 20);
        $this->expense('2026-12-27', 3);
        $this->expense('2026-12-28', 900);
        $this->expense('2026-12-31', 800);
        $this->expense('2027-01-01', 12);
        $this->expense('2027-01-07', 7);
        $this->expense('2027-01-08', 500);
        $this->owner->netWorthEntries()->create(['date' => '2026-12-31', 'assets' => 10, 'liabilities' => 2, 'net_worth' => 8, 'ledger_confirmed' => true]);
        BankStatementImport::factory()->for($this->owner)->parsed()->create();

        DB::enableQueryLog();
        $result = $reports->run('weekly_review', []);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertStringNotContainsString('budgets', implode("\n", array_column($queries, 'query')));
        $this->assertStringNotContainsString('net_worth_line_items', implode("\n", array_column($queries, 'query')));
        $this->assertSame('2027-01-01', $result['latest_recorded_date']);
        $this->assertSame(1, $result['pending_imports']);
        $data = $result['data'];
        $this->assertSame(['start' => '2026-12-21', 'end' => '2026-12-27', 'includes_today' => false, 'spending' => 2300], $data['last_week']);
        $this->assertSame(['start' => '2026-12-14', 'end' => '2026-12-20', 'includes_today' => false, 'spending' => 7500], $data['prior_week']);
        $this->assertSame(-5200, $data['spending_change']);
        $this->assertSame('2027-01-01', $data['upcoming']['start']);
        $this->assertSame('2027-01-07', $data['upcoming']['end']);
        $this->assertSame(1900, $data['upcoming']['ledger_spending']);
        $this->assertSame(['as_of' => '2027-01-01', 'confirmed_through' => '2026-12-31', 'status' => 'recent'], $data['freshness']);
    }

    public function test_empty_check_in_and_income_only_window_do_not_claim_zero_obligations(): void
    {
        $this->owner->transactions()->create(['date' => '2026-06-08', 'type' => 'income', 'amount' => 300]);
        $reports = new FinanceReports($this->owner, CarbonImmutable::parse('2026-06-07', 'Europe/London'));
        $data = $reports->run('weekly_review', [])['data'];
        $this->assertSame('unknown', $data['freshness']['status']);
        $this->assertNull($data['last_week']['spending']);
        $this->assertNull($data['prior_week']['spending']);
        $this->assertNull($data['spending_change']);
        $this->assertNull($data['largest_spending_changes']);
        $this->assertNull($data['upcoming']['ledger_spending']);
        $this->assertNull($data['upcoming']['ledger_investments']);
        $this->assertNull($data['upcoming']['ledger_transfers']);
        $this->assertNull($data['upcoming']['independent_plans']);
        $this->assertSame(0, $data['upcoming']['overdue_plan_count']);
    }

    public function test_weekly_change_is_zero_for_observed_equal_weeks_including_a_week_across_new_year(): void
    {
        $reports = new FinanceReports($this->owner, CarbonImmutable::parse('2027-01-04 09:00', 'Europe/London'));
        $this->expense('2026-12-27', 30);
        $this->expense('2026-12-28', 10);
        $this->expense('2027-01-03', 20);
        $data = $reports->run('weekly_review', [])['data'];
        $this->assertSame(['start' => '2026-12-28', 'end' => '2027-01-03', 'includes_today' => false, 'spending' => 3000], $data['last_week']);
        $this->assertSame(0, $data['spending_change']);
        $this->assertSame([], $data['largest_spending_changes']);
    }

    public function test_unknown_report_is_a_configuration_error(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('Unknown report.');
        $this->reports->run('undefined', []);
    }

    public function test_labels_require_plain_unicode_text_across_the_entire_string(): void
    {
        $this->assertSame('東京', Ledger::label('東京'));
        foreach (['1Shop', "Shop\n", str_repeat('é', 25)] as $label) {
            $this->assertSame('[withheld]', Ledger::label($label));
        }
    }

    public function test_month_groups_include_unobserved_periods_and_a_single_day_at_the_end(): void
    {
        $this->expense('2026-04-11', 4);
        $this->expense('2026-04-12', 5);
        $this->expense('2026-06-01', 7, ['is_recurring' => true, 'frequency' => 'monthly']);
        $data = $this->reports->run('cash_flow', [
            'start' => '2026-04-11', 'end' => '2026-06-01', 'group_by' => 'month',
        ])['data'];
        $this->assertFalse($data['includes_today']);
        $this->assertSame(3, $data['occurrences']);
        $this->assertSame(1, $data['from_recurrence']);
        $this->assertSame(3, $data['uncategorised']);
        $this->assertSame(['2026-04-11', '2026-05-01', '2026-06-01'], array_column($data['months'], 'start'));
        $this->assertSame(['2026-04-30', '2026-05-31', '2026-06-01'], array_column($data['months'], 'end'));
        $this->assertSame([true, false, true], array_column($data['months'], 'partial'));
        $this->assertSame([2, 0, 1], array_column($data['months'], 'occurrences'));
        $this->assertNull($data['months'][1]['totals']);
    }

    public function test_full_leap_month_ending_on_the_report_cutoff_is_complete(): void
    {
        $data = $this->reports->run('cash_flow', [
            'start' => '2024-02-01', 'end' => '2024-02-29', 'group_by' => 'month',
        ])['data'];
        $this->assertSame([[
            'start' => '2024-02-01', 'end' => '2024-02-29', 'partial' => false,
            'occurrences' => 0, 'totals' => null,
        ]], $data['months']);
    }

    public function test_search_matches_unicode_labels_and_orders_ties_by_newest_id_without_optional_filters(): void
    {
        $parent = Category::factory()->for($this->owner)->expense()->create(['name' => 'CAFÉ']);
        $child = Category::factory()->subcategoryOf($parent)->create(['name' => 'Lunch']);
        $saving = Category::factory()->for($this->owner)->expense()->create(['name' => 'Savings', 'expense_treatment' => 'saving']);
        $this->expense('2026-06-08', 7, ['category_id' => $child->id, 'description' => 'CAFÉ meal']);
        $this->expense('2026-06-08', 3, ['category_id' => $saving->id]);
        $this->expense('2026-06-08', 8);
        for ($i = 1; $i <= 17; $i++) {
            $this->expense('2026-06-01', $i);
        }
        $page = $this->reports->run('transaction_search', self::JUNE)['data'];
        $this->assertTrue($page['includes_today']);
        $this->assertSame(20, $page['matches']);
        $this->assertNull($page['next_page']);
        $this->assertSame([800, 300, 700, ...range(1700, 100, 100)], array_column($page['transactions'], 'amount'));
        $this->assertSame([
            'date' => '2026-06-08', 'amount' => 800, 'direction' => 'expense', 'treatment' => 'spending',
            'category' => 'Uncategorised', 'subcategory' => null, 'recurrence' => null,
        ], $page['transactions'][0]);
        $this->assertSame('transfer', $page['transactions'][1]['treatment']);
        $this->assertNull($page['transactions'][1]['subcategory']);
        $filtered = $this->reports->run('transaction_search', self::JUNE + ['merchant' => 'café', 'category' => 'CafÉ'])['data'];
        $this->assertSame(['Lunch'], array_column($filtered['transactions'], 'subcategory'));
        $this->assertSame(['CAFÉ'], array_column($filtered['transactions'], 'category'));
    }

    public function test_exact_budget_and_category_limits_and_risk_order(): void
    {
        $ids = Category::factory(100)->for($this->owner)->expense()->create()->modelKeys();
        $budgets = [];
        $expenses = [];
        foreach ($ids as $index => $id) {
            $base = ['category_id' => $id, 'user_id' => $this->owner->id];
            $budgets[] = $base + ['month' => 6, 'year' => 2026, 'amount' => 100];
            $expenses[] = $base + ['type' => 'expense', 'date' => '2026-06-08', 'amount' => $index + 1];
        }
        DB::table('budgets')->insert($budgets);
        DB::table('transactions')->insert($expenses);
        $data = $this->reports->run('budget_performance', [])['data'];
        $this->assertTrue($data['has_ledger_activity']);
        $this->assertSame('2026-06-30', $data['projected_through']);
        $this->assertCount(100, $data['budgets']);
        $this->assertSame('spending_limit', $data['budgets'][0]['kind']);
        $this->assertSame(9900, $data['budgets'][1]['actual']);
        $this->assertSame(100, $data['budgets'][1]['remaining']);
        $flow = $this->reports->run('cash_flow', self::JUNE + ['group_by' => 'category'])['data'];
        $this->assertCount(100, $flow['categories']);
        $this->assertEqualsCanonicalizing(array_column($data['budgets'], 'category'), array_column($flow['categories'], 'category'));
        $this->assertSame([10000, 9900, 9800, 9700, 9600], array_slice(array_column($data['budgets'], 'actual'), 0, 5));
    }

    public function test_weekly_comparison_requires_observations_in_both_weeks_and_omits_internal_ids(): void
    {
        $this->expense('2026-05-29', 2);
        $week = $this->reports->run('weekly_review', [])['data'];
        $this->assertNull($week['largest_spending_changes']);
        $this->assertArrayNotHasKey('position', $week);
        $this->assertNull($week['last_week']['spending']);
        $this->assertNull($week['spending_change']);
        $this->assertSame('2026-06-14', $week['upcoming']['end']);
        foreach (['Food', 'Water', 'Power', 'Travel', 'Phone', 'Rent'] as $index => $name) {
            $category = Category::factory()->for($this->owner)->expense()->create(['name' => $name]);
            $this->expense('2026-06-02', 10 + $index, ['category_id' => $category->id]);
        }
        $changes = $this->reports->run('weekly_review', [])['data']['largest_spending_changes'];
        $this->assertSame(['Rent'], array_column($changes, 'category'));
        $this->assertSame(['category' => 'Rent', 'previous' => 0, 'current' => 1500, 'change' => 1500], $changes[0]);
    }

    public function test_trends_compare_recurring_spending_with_the_matched_previous_month_only(): void
    {
        $monthly = ['frequency' => 'monthly', 'is_recurring' => true];
        $this->expense('2025-06-02', 30, $monthly + ['recurring_until' => '2025-06-30']);
        $this->expense('2026-05-02', 4, $monthly + ['recurring_until' => '2026-05-31']);
        $this->expense('2026-05-09', 40, $monthly);
        $this->expense('2026-06-01', 7, $monthly);
        $current = $this->reports->run('financial_trends', [])['data'];
        $this->assertSame('matched day, clamped to month end', $current['comparison']);
        $this->assertSame('tenths of a percent', $current['rate_unit']);
        $this->assertSame('2026-05-08', $current['month']['through']);
        $this->assertSame('2025-06-08', $current['year']['through']);
        $this->assertSame([['category' => 'Uncategorised', 'previous' => 400, 'current' => 700, 'change' => 300]], $current['recurring_spending_changes']);
        $past = $this->reports->run('financial_trends', ['month' => '2026-05'])['data'];
        $this->assertSame('full months', $past['comparison']);
        $this->assertSame('2026-05-01', $past['start']);
        $this->assertNull($past['recurring_spending_changes']);
    }

    public function test_weekly_outlook_summarises_every_payment_without_combining_sources_or_counting_overdue_plans_as_due(): void
    {
        foreach (['2026-06-07' => 400, '2026-06-08' => 14, '2026-06-14' => 32, '2026-06-15' => 800] as $date => $amount) {
            $this->owner->plannedPayments()->create(['name' => 'Water', 'amount' => $amount, 'first_due_on' => $date, 'frequency' => 'once']);
        }
        foreach (['investment' => 75, 'saving' => 99] as $treatment => $amount) {
            $category = Category::factory()->for($this->owner)->expense()->create(['expense_treatment' => $treatment]);
            $this->expense('2026-06-08', $amount, ['category_id' => $category->id]);
        }
        foreach (range(1, 21) as $amount) {
            $this->expense('2026-06-14', $amount);
        }
        $this->expense('2026-06-15', 555);
        $this->assertSame([
            'start' => '2026-06-08', 'end' => '2026-06-14',
            'basis' => 'Includes today. Settlement unknown. Independent plans may overlap ledger entries. Never add them together.',
            'ledger_spending' => 23100, 'ledger_investments' => 7500, 'ledger_transfers' => 9900,
            'independent_plans' => 4600, 'overdue_plan_count' => 1,
        ], $this->reports->run('weekly_review', [])['data']['upcoming']);
    }

    public function test_transfer_only_week_has_observed_zero_spending_and_keeps_overdue_plans_separate(): void
    {
        $saving = Category::factory()->for($this->owner)->expense()->create(['expense_treatment' => 'saving']);
        $this->expense('2026-05-31', 12);
        $this->expense('2026-06-01', 100, ['category_id' => $saving->id]);
        $this->expense('2026-06-08', 300, ['category_id' => $saving->id]);
        $this->owner->plannedPayments()->create(['name' => 'Water', 'amount' => 22, 'first_due_on' => '2026-06-07', 'frequency' => 'once']);
        $data = $this->reports->run('weekly_review', [])['data'];
        $this->assertSame(0, $data['last_week']['spending']);
        $this->assertSame(-1200, $data['spending_change']);
        $this->assertSame(-1200, $data['largest_spending_changes'][0]['change']);
        $this->assertSame(0, $data['upcoming']['ledger_spending']);
        $this->assertSame(30000, $data['upcoming']['ledger_transfers']);
        $this->assertNull($data['upcoming']['independent_plans']);
        $this->assertSame(1, $data['upcoming']['overdue_plan_count']);
    }

    public function test_weekly_plan_limit_is_inclusive_and_overflow_fails_without_partial_totals(): void
    {
        $plan = ['user_id' => $this->owner->id, 'name' => 'Water', 'amount' => 1, 'first_due_on' => '2026-06-08', 'frequency' => 'once'];
        DB::table('planned_payments')->insert(array_fill(0, 500, $plan));
        $this->assertSame(50000, $this->reports->run('weekly_review', [])['data']['upcoming']['independent_plans']);
        DB::table('planned_payments')->insert($plan);
        $this->expectException(LengthException::class);
        $this->reports->run('weekly_review', []);
    }

    public function test_upcoming_includes_the_final_day_and_sorts_each_day_by_amount_before_paging(): void
    {
        foreach (['2026-06-07', '2026-06-08', '2026-06-14', '2026-06-15'] as $date) {
            $this->owner->plannedPayments()->create(['name' => 'Water', 'amount' => 42, 'first_due_on' => $date, 'frequency' => 'once']);
        }
        for ($i = 17; $i > 0; $i--) {
            $this->expense('2026-06-08', $i);
        }
        $window = ['days' => 7];
        $page = $this->reports->run('upcoming_payments', $window)['data'];
        $this->assertSame('2026-06-08', $page['start']);
        $this->assertSame('2026-06-14', $page['end']);
        $this->assertSame(20, $page['matches']);
        $this->assertCount(20, $page['items']);
        $this->assertNull($page['next_page']);
        $this->assertSame([
            'source' => 'independent_plan', 'date' => '2026-06-07', 'overdue' => true,
            'label' => 'Water', 'amount' => 4200, 'frequency' => 'once',
        ], $page['items'][0]);
        $this->assertSame('ledger', $page['items'][1]['source']);
        $this->assertSame([4200, ...range(100, 1700, 100), 4200, 4200], array_column($page['items'], 'amount'));
        $this->assertFalse($page['items'][18]['overdue']);
        $this->expense('2026-06-10', 1);
        $first = $this->reports->run('upcoming_payments', $window)['data'];
        $this->assertSame(2, $first['next_page']);
        $this->assertCount(20, $first['items']);
        $second = $this->reports->run('upcoming_payments', $window + ['page' => 2])['data'];
        $this->assertSame(['2026-06-14'], array_column($second['items'], 'date'));
        $this->assertNull($second['next_page']);
        $this->assertSame('2026-07-07', $this->reports->run('upcoming_payments', [])['data']['end']);
    }

    public function test_history_uses_the_next_page_as_baseline_and_preserves_missing_timestamps(): void
    {
        foreach (range(1, 20) as $day) {
            DB::table('net_worth_entries')->insert([
                'user_id' => $this->owner->id, 'date' => sprintf('2026-05-%02d', $day),
                'assets' => $day, 'liabilities' => 1, 'net_worth' => $day - 1,
            ]);
        }
        $range = ['start' => '2026-05-01', 'end' => '2026-05-20'];
        $first = $this->reports->run('net_worth_history', $range)['data'];
        $this->assertSame(2, $first['next_page']);
        $this->assertCount(10, $first['snapshots']);
        $this->assertSame('2026-05-20', $first['snapshots'][0]['as_of']);
        $this->assertNull($first['snapshots'][0]['updated_at']);
        $this->assertSame('2026-05-10', $first['snapshots'][9]['since']);
        $this->assertSame(100, $first['snapshots'][9]['net_worth_change']);
        $second = $this->reports->run('net_worth_history', $range + ['page' => 2])['data'];
        $this->assertNull($second['next_page']);
        $this->assertCount(10, $second['snapshots']);
        $this->assertSame('2026-05-10', $second['snapshots'][0]['as_of']);
        $this->assertNull($second['snapshots'][9]['since']);
        $this->assertNull($second['snapshots'][9]['net_worth_change']);
    }

    public function test_line_changes_require_unique_visible_labels_of_the_same_type(): void
    {
        foreach (['2026-06-01' => ['Bank', 'Fund', 'Card 123'], '2026-06-02' => ['Bank', 'Bank', 'Card 123', 'Fund']] as $date => $labels) {
            $entry = $this->owner->netWorthEntries()->create(['date' => $date, 'assets' => 30, 'liabilities' => 0, 'net_worth' => 30]);
            foreach ($labels as $i => $label) {
                $entry->lineItems()->create([
                    'user_id' => $this->owner->id, 'category' => $label, 'amount' => 10,
                    'type' => $i === 3 ? 'liability' : 'asset',
                ]);
            }
        }
        $snapshot = $this->reports->run('net_worth_history', self::JUNE)['data']['snapshots'][0];
        $this->assertSame(['Bank', 'Bank', '[withheld]', 'Fund'], array_column($snapshot['lines'], 'label'));
        $this->assertSame([null, null, null, null], array_column($snapshot['lines'], 'label_change'));
    }

    public function test_snapshot_accepts_exactly_two_hundred_lines(): void
    {
        $entry = $this->owner->netWorthEntries()->create(['date' => '2026-06-02', 'assets' => 200, 'liabilities' => 0, 'net_worth' => 200]);
        DB::table('net_worth_line_items')->insert(array_fill(0, 200, [
            'user_id' => $this->owner->id, 'net_worth_entry_id' => $entry->id,
            'category' => 'Fund', 'type' => 'asset', 'amount' => 1,
        ]));
        $snapshot = $this->reports->run('financial_overview', [])['data']['snapshot'];
        $this->assertCount(200, $snapshot['lines']);
        $this->assertSame($entry->updated_at?->startOfSecond()->toIso8601String(), $snapshot['updated_at']);
    }

    public function test_database_queries_fetch_only_the_limit_and_one_overflow_row(): void
    {
        DB::enableQueryLog();
        $this->reports->run('weekly_review', []);
        $this->reports->run('budget_performance', []);
        $this->reports->run('net_worth_history', self::JUNE);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        foreach (['transactions' => 5001, 'planned_payments' => 501, 'budgets' => 101,
            'net_worth_entries' => 11, 'net_worth_line_items' => 201] as $table => $limit) {
            $this->assertMatchesRegularExpression('/from ["\x60]?' . $table . '["\x60]? .* limit ' . $limit . '\b/i', implode("\n", $queries));
        }
    }

    public function test_completed_plans_do_not_use_the_limit_and_projection_uses_the_requested_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01'));
        foreach (['once', 'quarterly'] as $frequency) {
            $this->owner->plannedPayments()->create([
                'name' => 'Water', 'frequency' => $frequency, 'first_due_on' => '2026-03-08',
                'completed_occurrences' => 1, 'amount' => 9,
            ]);
        }
        $items = PlannedPayments::nextTwelveMonths($this->owner->id, CarbonImmutable::parse('2026-06-08'), 1);
        $this->assertSame(['2026-06-08', '2026-09-08', '2026-12-08', '2027-03-08', '2027-06-08'],
            $items->map(static fn (array $item): string => $item['due']->toDateString())->all());
    }

    public function test_candidate_limit_applies_even_when_no_recurrence_falls_in_the_window(): void
    {
        $day = CarbonImmutable::parse('2026-06-08');
        $monthly = ['is_recurring' => true, 'frequency' => 'monthly'];
        $this->expense('2026-05-01', 1, $monthly);
        $this->assertCount(0, TransactionReport::projectedForRange($this->owner->id, $day, $day, limit: 1));
        $this->expense('2026-05-02', 2, $monthly);
        $this->expectException(LengthException::class);
        TransactionReport::projectedForRange($this->owner->id, $day, $day, limit: 1);
    }

    public function test_projection_eager_loads_the_parent_and_only_exceptions_in_the_inclusive_window(): void
    {
        $parent = Category::factory()->for($this->owner)->expense()->create();
        $child = Category::factory()->subcategoryOf($parent)->create();
        $series = $this->expense('2026-05-25', 1, [
            'category_id' => $child->id, 'is_recurring' => true, 'frequency' => 'weekly',
        ]);
        foreach (['2026-05-25', '2026-06-01', '2026-06-15', '2026-06-22'] as $date) {
            $series->occurrenceExceptions()->create(['date' => $date]);
        }
        $rows = TransactionReport::projectedForRange(
            $this->owner->id, CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-15'), limit: 2,
        );
        $row = $rows->sole();
        $this->assertSame('2026-06-08', $row->date->toDateString());
        $this->assertTrue($row->category?->relationLoaded('parent'));
        $this->assertTrue($row->relationLoaded('occurrenceExceptions'));
        $this->assertSame(['2026-06-01', '2026-06-15'], $row->occurrenceExceptions->pluck('date')->map->toDateString()->sort()->values()->all());
    }

    public function test_bounded_projection_reads_each_schedule_and_its_exceptions_only_once(): void
    {
        $start = CarbonImmutable::parse('2026-06-01');
        $this->expense('2026-06-01', 1, ['is_recurring' => true, 'frequency' => 'weekly']);
        $this->expense('2026-06-02', 2, ['is_recurring' => true, 'frequency' => 'weekly']);

        // One query for the schedules and one eager load for all their exceptions.
        $this->expectsDatabaseQueryCount(2);
        $rows = TransactionReport::projectedForRange($this->owner->id, $start, $start->addWeek(), limit: 3);
        $this->assertCount(3, $rows);
    }

    public function test_exact_expansion_limit_returns_the_same_rows_as_the_dashboard(): void
    {
        $start = CarbonImmutable::parse('2026-06-01');
        $end = $start->addWeek();
        $this->expense('2026-06-01', 2, ['is_recurring' => true, 'frequency' => 'weekly']);
        foreach ([2, null] as $limit) {
            $rows = TransactionReport::projectedForRange($this->owner->id, $start, $end, limit: $limit);
            $this->assertSame(['2026-06-01', '2026-06-08'], $rows->map(static fn (Transaction $row): string => $row->date->toDateString())->all());
        }
    }
}
