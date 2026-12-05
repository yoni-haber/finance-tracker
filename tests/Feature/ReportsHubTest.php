<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Reports\ReportsHub;
use App\Models\Budget;
use App\Models\Category;
use App\Models\NetWorthEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ReportInsights;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ReportsHubTest extends TestCase
{
    use RefreshDatabase;

    public function test_mount_sets_default_range_to_12_months(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->assertSet('range', '12_months')
            ->assertSet('budgetBaseline.median', ['income' => 0, 'spending' => 0, 'surplus' => 0, 'remainder' => 0])
            ->assertSee('No completed months with income, spending or investment activity in this range.');
    }

    public function test_mount_initializes_chart_data_with_required_keys(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $chartData = $testable->get('chartData');
        $this->assertArrayHasKey('labels', $chartData);
        $this->assertArrayHasKey('income', $chartData);
        $this->assertArrayHasKey('spending', $chartData);
        $this->assertArrayHasKey('invested', $chartData);
        $this->assertArrayHasKey('savings', $chartData);
    }

    public function test_mount_initializes_net_worth_chart_data_with_required_keys(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $netWorthData = $testable->get('netWorthChartData');
        $this->assertArrayHasKey('labels', $netWorthData);
        $this->assertArrayHasKey('netWorth', $netWorthData);
    }

    public function test_budget_baseline_summarises_completed_months_and_rolls_up_spending(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $rent = Category::factory()->for($user)->expense()->create(['name' => 'Rent']);
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $groceries = Category::factory()->for($user)->expense()->create(['name' => 'Groceries', 'parent_id' => $food->id]);
        $saving = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        $investment = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_INVESTMENT]);
        $user->transactions()->createMany([
            ['date' => '2023-12-01', 'type' => 'income', 'amount' => '5000.00'],
            ['date' => '2024-02-01', 'type' => 'income', 'amount' => '2000.00'],
            ['date' => '2024-02-02', 'type' => 'expense', 'category_id' => $rent->id, 'amount' => '399.00'],
            ['date' => '2024-02-02', 'type' => 'expense', 'category_id' => $rent->id, 'amount' => '1.00'],
            ['date' => '2024-02-03', 'type' => 'expense', 'category_id' => $food->id, 'amount' => '200.00'],
            ['date' => '2024-02-04', 'type' => 'expense', 'category_id' => $saving->id, 'amount' => '300.00'],
            ['date' => '2024-02-05', 'type' => 'expense', 'category_id' => $investment->id, 'amount' => '250.00'],
            ['date' => '2024-03-01', 'type' => 'income', 'amount' => '1900.00'],
            ['date' => '2024-03-02', 'type' => 'expense', 'category_id' => $rent->id, 'amount' => '400.00'],
            ['date' => '2024-03-03', 'type' => 'expense', 'amount' => '2100.01'],
            ['date' => '2024-05-01', 'type' => 'income', 'amount' => '2200.00'],
            ['date' => '2024-05-02', 'type' => 'expense', 'category_id' => $rent->id, 'amount' => '400.00'],
            ['date' => '2024-05-03', 'type' => 'expense', 'category_id' => $groceries->id, 'amount' => '300.00'],
            ['date' => '2024-05-04', 'type' => 'expense', 'category_id' => $investment->id, 'amount' => '600.00'],
            ['date' => '2024-06-01', 'type' => 'income', 'amount' => '9000.00'],
        ]);
        Transaction::factory()->create(['date' => '2024-04-01', 'type' => 'income', 'amount' => '8000.00']);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '6_months');
        $baseline = $testable->get('budgetBaseline');
        $this->assertSame(5, $baseline['completedMonths']);
        $this->assertSame(['Feb 2024', 'Mar 2024', 'May 2024'], array_column($baseline['months'], 'label'));
        $this->assertSame(['income' => 200000, 'spending' => 70000, 'surplus' => 140000, 'remainder' => 90000], $baseline['median']);
        $this->assertSame(1, $baseline['deficitMonths']);
        $this->assertSame([
            ['id' => null, 'name' => 'Uncategorised', 'average' => 70000, 'peak' => 210001, 'peakMonth' => 'Mar 2024'],
            ['id' => $rent->id, 'name' => 'Rent', 'average' => 40000, 'peak' => 40000, 'peakMonth' => 'Feb 2024'],
            ['id' => $food->id, 'name' => 'Food', 'average' => 16667, 'peak' => 30000, 'peakMonth' => 'May 2024'],
        ], $baseline['categories']);
        $testable->assertSee('View completed months')
            ->set('range', '3_months')
            ->assertSet('budgetBaseline.completedMonths', 2)
            ->assertSet('budgetBaseline.median.remainder', 90000);
    }

    public function test_budget_baseline_rounds_even_month_medians_and_excludes_break_even_months_from_deficit_count(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $rent = Category::factory()->for($user)->expense()->create(['name' => 'Rent']);
        $investment = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_INVESTMENT]);
        $user->transactions()->createMany([
            ['date' => '2024-04-01', 'type' => 'income', 'amount' => '1000.01'],
            ['date' => '2024-04-02', 'type' => 'expense', 'category_id' => $rent->id, 'amount' => '1000.01'],
            ['date' => '2024-05-01', 'type' => 'income', 'amount' => '1000.00'],
            ['date' => '2024-05-02', 'type' => 'expense', 'category_id' => $rent->id, 'amount' => '1000.00'],
            ['date' => '2024-05-03', 'type' => 'expense', 'category_id' => $investment->id, 'amount' => '0.01'],
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months')
            ->assertSet('budgetBaseline.median', ['income' => 100001, 'spending' => 100001, 'surplus' => 0, 'remainder' => -1])
            ->assertSet('budgetBaseline.deficitMonths', 1)
            ->assertSet('budgetBaseline.categories', [
                ['id' => $rent->id, 'name' => 'Rent', 'average' => 100001, 'peak' => 100001, 'peakMonth' => 'Apr 2024'],
            ]);
    }

    public function test_budget_baseline_respects_the_transaction_mode_and_recurring_exceptions(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $salary = Transaction::factory()->for($user)->create([
            'date' => '2024-03-01', 'type' => 'income', 'amount' => '1500.00',
            'is_recurring' => true, 'frequency' => 'monthly',
        ]);
        $salary->occurrenceExceptions()->create(['date' => '2024-04-01']);
        $user->transactions()->create(['date' => '2024-05-02', 'type' => 'expense', 'amount' => '100.00']);

        Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months')
            ->assertSet('budgetBaseline.months.0.label', 'May 2024')
            ->assertSet('budgetBaseline.median.remainder', 140000)
            ->set('transactionMode', 'recorded')
            ->assertSet('budgetBaseline.median.remainder', -10000)
            ->assertSet('budgetBaseline.deficitMonths', 1)
            ->assertSee('Uses recorded entries only.');
    }

    public function test_net_worth_change_reports_asset_and_liability_movements_between_snapshots(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-04-01', 'assets' => '1000.20', 'liabilities' => '300.10', 'net_worth' => '700.10',
        ]);
        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-05-01', 'assets' => '975.50', 'liabilities' => '200.25', 'net_worth' => '775.25',
        ]);
        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-06-16', 'assets' => '1500.00', 'liabilities' => '0.00', 'net_worth' => '1500.00',
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)
            ->assertViewHas('netWorthChange', [
                'from' => 'Apr 01, 2024', 'to' => 'May 01, 2024',
                'assets' => -2470, 'liabilities' => -9985, 'netWorth' => 7515,
            ])
            ->assertSee('+£75.15');
    }

    public function test_summary_category_changes_and_budget_performance_share_report_period(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        $savings = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        Budget::factory()->for($user)->for($food, 'category')->create(['month' => 6, 'year' => 2024, 'amount' => '100.00']);
        Transaction::factory()->for($user)->for($food)->create(['type' => Transaction::TYPE_EXPENSE, 'amount' => '20.00', 'date' => '2024-05-04']);
        Transaction::factory()->for($user)->for($food)->create(['type' => Transaction::TYPE_EXPENSE, 'amount' => '60.00', 'date' => '2024-06-04']);
        Transaction::factory()->for($user)->for($savings)->create(['type' => Transaction::TYPE_EXPENSE, 'amount' => '10.00', 'date' => '2024-06-05']);
        Transaction::factory()->for($user)->create(['type' => Transaction::TYPE_INCOME, 'amount' => '100.00', 'date' => '2024-06-06']);
        Transaction::factory()->for($otherUser)->create(['type' => Transaction::TYPE_INCOME, 'amount' => '900.00', 'date' => '2024-06-06']);

        Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months')
            ->assertViewHas('insights', fn (array $insights): bool => $insights['income'] === 10000 && $insights['spending'] === 8000 && $insights['spendingRate'] === 80 && $insights['invested'] === 0 && $insights['savings'] === 2000 && $insights['savingsRate'] === 20)
            ->assertViewHas('categoryChanges', fn (array $changes): bool => $changes[0]['category'] === 'Food' && $changes[0]['category_id'] === $food->id && $changes[0]['current'] === 6000 && $changes[0]['previous'] === 2000 && $changes[0]['change'] === 4000)
            ->assertViewHas('budgetData', fn (array $data): bool => $data['hasBudgets'] && $data['planned'][2] === 100.0 && $data['spent'][2] === 60.0)
            ->assertSee('Spending budget performance')
            ->assertSee('80% of income');
    }

    public function test_investment_goals_are_excluded_from_spending_budget_chart(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $spending = Category::factory()->for($user)->expense()->create();
        $investment = Category::factory()->for($user)->expense()->create([
            'expense_treatment' => Category::TREATMENT_INVESTMENT,
        ]);
        Budget::factory()->for($user)->for($spending, 'category')->create([
            'month' => 6, 'year' => 2024, 'amount' => '100.00',
        ]);
        Budget::factory()->for($user)->for($investment, 'category')->create([
            'month' => 6, 'year' => 2024, 'amount' => '200.00',
        ]);
        $user->transactions()->createMany([
            ['type' => 'income', 'amount' => '300.00', 'date' => '2024-06-01'],
            ['type' => 'expense', 'category_id' => $spending->id, 'amount' => '30.00', 'date' => '2024-06-02'],
            ['type' => 'expense', 'category_id' => $investment->id, 'amount' => '50.00', 'date' => '2024-06-03'],
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months')
            ->assertViewHas('insights', fn (array $insights): bool => $insights['invested'] === 5000 && $insights['savings'] === 22000 && $insights['investmentRate'] === 17)
            ->assertSee('17% of income')
            ->assertViewHas('budgetData', fn (array $data): bool => $data['planned'][2] === 100.0 && $data['spent'][2] === 30.0);
    }

    public function test_category_changes_include_only_spending_from_the_two_comparison_months_and_rank_six_categories(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $categories = [];
        foreach (range(1, 7) as $index) {
            $category = Category::factory()->for($user)->expense()->create(['name' => sprintf('Group %d', $index)]);
            $categories[] = $category;
            Transaction::factory()->for($user)->for($category)->create([
                'type' => Transaction::TYPE_EXPENSE,
                'amount' => $index * 10 . '.00',
                'date' => '2024-06-04',
            ]);
        }

        Transaction::factory()->for($user)->for($categories[0])->create([
            'type' => Transaction::TYPE_EXPENSE, 'amount' => '80.00', 'date' => '2024-05-04',
        ]);
        Transaction::factory()->for($user)->for($categories[6])->create([
            'type' => Transaction::TYPE_EXPENSE, 'amount' => '500.00', 'date' => '2024-04-04',
        ]);
        $saving = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        Transaction::factory()->for($user)->for($saving)->create([
            'type' => Transaction::TYPE_EXPENSE, 'amount' => '1000.00', 'date' => '2024-06-04',
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months')
            ->assertViewHas('categoryChanges', fn (array $changes): bool => count($changes) === 6
                && array_column($changes, 'category') === ['Group 1', 'Group 7', 'Group 6', 'Group 5', 'Group 4', 'Group 3']
                && $changes[0]['previous'] === 8000
                && $changes[0]['current'] === 1000
                && $changes[0]['change'] === -7000);
    }

    public function test_budget_performance_starts_at_the_selected_range_boundary(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        foreach ([2 => '900.00', 3 => '100.00', 4 => '200.00', 6 => '300.00'] as $month => $amount) {
            Budget::factory()->for($user)->for($category, 'category')->create([
                'month' => $month, 'year' => 2024, 'amount' => $amount,
            ]);
        }

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months')
            ->assertViewHas('budgetData', fn (array $data): bool => $data['labels'] === ['Apr 2024', 'May 2024', 'Jun 2024']
                && $data['planned'] === [200.0, 0.0, 300.0]
                && $data['hasBudgets']);
    }

    public function test_budget_query_is_bounded_to_the_three_report_months(): void
    {
        $user = User::factory()->create();
        $budgetQueries = [];
        DB::listen(static function ($query) use (&$budgetQueries): void {
            if (str_contains($query->sql, 'year * 12 + month between ? and ?')) {
                $budgetQueries[] = $query->bindings;
            }
        });

        $data = ReportInsights::budgets($user->id, collect(), new CarbonImmutable('2024-06-01'), 3);

        $this->assertSame([[$user->id, 24292, 24294]], $budgetQueries);
        $this->assertSame(['labels', 'planned', 'spent', 'hasBudgets'], array_keys($data));
        $this->assertSame(['Apr 2024', 'May 2024', 'Jun 2024'], $data['labels']);
    }

    public function test_ytd_comparison_uses_the_previous_calendar_month_at_year_start(): void
    {
        Carbon::setTestNow('2024-01-15');
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        Transaction::factory()->for($user)->for($food)->create([
            'type' => Transaction::TYPE_EXPENSE, 'amount' => '20.00', 'date' => '2023-12-04',
        ]);
        Transaction::factory()->for($user)->for($food)->create([
            'type' => Transaction::TYPE_EXPENSE, 'amount' => '60.00', 'date' => '2024-01-04',
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', 'ytd')
            ->assertViewHas('categoryChanges', fn (array $changes): bool => count($changes) === 1
                && $changes[0]['previous'] === 2000
                && $changes[0]['current'] === 6000
                && $changes[0]['change'] === 4000);
    }

    public function test_ytd_comparison_in_february_uses_january_and_february_only(): void
    {
        Carbon::setTestNow('2024-02-15');
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        foreach (['2023-12-04' => '90.00', '2024-01-04' => '20.00', '2024-02-04' => '60.00'] as $date => $amount) {
            Transaction::factory()->for($user)->for($food)->create([
                'type' => Transaction::TYPE_EXPENSE, 'amount' => $amount, 'date' => $date,
            ]);
        }

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', 'ytd')
            ->assertViewHas('categoryChanges', fn (array $changes): bool => count($changes) === 1
                && $changes[0]['previous'] === 2000
                && $changes[0]['current'] === 6000
                && $changes[0]['change'] === 4000);
    }

    public function test_empty_budget_performance_stays_empty_and_a_middle_month_budget_remains_visible(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $testable = Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months');
        $testable->assertViewHas('budgetData', fn (array $data): bool => !$data['hasBudgets']
            && $data['planned'] === [0.0, 0.0, 0.0]);

        $category = Category::factory()->for($user)->expense()->create();
        Budget::factory()->for($user)->for($category, 'category')->create([
            'month' => 5, 'year' => 2024, 'amount' => '50.00',
        ]);
        $testable->set('range', '6_months')->set('range', '3_months')
            ->assertViewHas('budgetData', fn (array $data): bool => $data['hasBudgets']
                && $data['planned'] === [0.0, 50.0, 0.0]);
    }

    public function test_category_changes_are_empty_when_there_is_no_spending(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $income = Category::factory()->for($user)->income()->create();
        $saving = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_SAVING]);
        Transaction::factory()->for($user)->for($income)->create([
            'type' => Transaction::TYPE_INCOME, 'amount' => '100.00', 'date' => '2024-06-04',
        ]);
        Transaction::factory()->for($user)->for($saving)->create([
            'type' => Transaction::TYPE_EXPENSE, 'amount' => '20.00', 'date' => '2024-06-04',
        ]);

        Livewire::actingAs($user)->test(ReportsHub::class)->set('range', '3_months')
            ->assertViewHas('categoryChanges', []);
    }

    public function test_recorded_mode_excludes_generated_recurring_occurrences(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create(['type' => Transaction::TYPE_INCOME, 'amount' => '50.00', 'date' => '2024-04-01', 'is_recurring' => true, 'frequency' => 'monthly']);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months');

        $testable->assertViewHas('insights', fn (array $insights): bool => $insights['income'] === 15000);
        $testable->set('transactionMode', 'recorded');
        $testable->assertViewHas('insights', fn (array $insights): bool => $insights['income'] === 5000)
            ->assertSee('Recorded entries only');
    }

    public function test_category_changes_follow_the_selected_transaction_mode(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        $food = Category::factory()->for($user)->expense()->create(['name' => 'Food']);
        Transaction::factory()->for($user)->for($food)->create([
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '20.00',
            'date' => '2024-05-04',
            'is_recurring' => true,
            'frequency' => 'monthly',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);
        $testable->assertViewHas('categoryChanges', fn (array $changes): bool => count($changes) === 1
            && $changes[0]['previous'] === 2000
            && $changes[0]['current'] === 2000);

        $testable->set('transactionMode', 'recorded')
            ->assertViewHas('categoryChanges', fn (array $changes): bool => count($changes) === 1
                && $changes[0]['previous'] === 2000
                && $changes[0]['current'] === 0);
    }

    public function test_invalid_transaction_mode_returns_to_projected_data(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create([
            'type' => Transaction::TYPE_INCOME,
            'amount' => '50.00',
            'date' => '2024-04-01',
            'is_recurring' => true,
            'frequency' => 'monthly',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);
        $testable->set('transactionMode', 'recorded');
        $testable->assertViewHas('insights', fn (array $insights): bool => $insights['income'] === 5000);
        $testable->set('transactionMode', 'invalid')
            ->assertSet('transactionMode', 'projected')
            ->assertViewHas('insights', fn (array $insights): bool => $insights['income'] === 15000);
    }

    public function test_transaction_mode_update_rejects_unauthenticated_calls(): void
    {
        try {
            new ReportsHub()->updatedTransactionMode();
            $this->fail('Expected the transaction mode update to require authentication.');
        } catch (HttpException $httpException) {
            $this->assertSame(401, $httpException->getStatusCode());
        }
    }

    public function test_render_passes_range_options_to_view(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->assertViewHas('rangeOptions', [
                '3_months' => 'Last 3 Months',
                '6_months' => 'Last 6 Months',
                '12_months' => 'Last 12 Months',
                'ytd' => 'Year to Date',
            ]);
    }

    public function test_render_passes_chart_data_and_net_worth_chart_data_to_view(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->assertViewHas('chartData')
            ->assertViewHas('netWorthChartData');
    }

    public function test_chart_data_for_3_months_produces_3_labels(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '3_months'); // triggers updatedRange automatically

        $this->assertCount(3, $testable->get('chartData')['labels']);
    }

    public function test_chart_data_for_6_months_produces_6_labels(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '6_months');

        $this->assertCount(6, $testable->get('chartData')['labels']);
    }

    public function test_chart_data_for_12_months_produces_12_labels(): void
    {
        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '12_months');

        $this->assertCount(12, $testable->get('chartData')['labels']);
    }

    public function test_chart_data_for_ytd_produces_labels_equal_to_current_month_number(): void
    {
        Carbon::setTestNow('2024-04-15');

        $user = User::factory()->create();

        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', 'ytd');

        // April is month 4, so YTD covers Jan–Apr = 4 labels
        $this->assertCount(4, $testable->get('chartData')['labels']);
    }

    public function test_chart_data_sums_income_spending_and_saving_correctly_for_current_month(): void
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

        $savings = Category::factory()->for($user)->expense()->create([
            'expense_treatment' => Category::TREATMENT_SAVING,
        ]);

        Transaction::factory()->for($user)->for($savings)->create([
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '200.00',
            'date' => '2024-06-07',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        Transaction::factory()->for($user)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_EXPENSE,
            'amount' => '350.00',
            'date' => '2024-06-05',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '12_months'); // re-set to trigger updatedRange

        $chartData = $testable->get('chartData');
        // June 2024 is the last label in a 12-month window ending today
        $lastIndex = count($chartData['labels']) - 1;
        $this->assertStringContainsString('Jun 2024', (string) $chartData['labels'][$lastIndex]);
        $this->assertEqualsWithDelta(1000.0, $chartData['income'][$lastIndex], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(350.0, $chartData['spending'][$lastIndex], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.0, $chartData['invested'][$lastIndex], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(650.0, $chartData['savings'][$lastIndex], PHP_FLOAT_EPSILON);
    }

    public function test_chart_data_does_not_include_other_users_transactions(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        Transaction::factory()->for($otherUser)->create([
            'category_id' => null,
            'type' => Transaction::TYPE_INCOME,
            'amount' => '9999.00',
            'date' => '2024-06-10',
            'is_recurring' => false,
            'frequency' => null,
        ]);

        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '12_months'); // re-set to trigger updatedRange

        $chartData = $testable->get('chartData');
        $lastIndex = count($chartData['labels']) - 1;

        $this->assertEqualsWithDelta(0.0, $chartData['income'][$lastIndex], PHP_FLOAT_EPSILON);
    }

    public function test_updated_range_resets_to_12_months_when_given_invalid_value(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', 'not_a_valid_range')
            ->assertSet('range', '12_months');
    }

    public function test_updated_range_dispatches_reports_chart_data_event(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '6_months')
            ->assertDispatched('reports-chart-data');
    }

    public function test_updated_range_replaces_chart_data_with_new_range_label_count(): void
    {
        $user = User::factory()->create();

        // Start at 12_months (12 labels), switch to 3_months (3 labels)
        $testable = Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->set('range', '3_months');

        $this->assertCount(3, $testable->get('chartData')['labels']);
        $this->assertCount(3, $testable->get('chartData')['income']);
        $this->assertCount(3, $testable->get('chartData')['spending']);
        $this->assertCount(3, $testable->get('chartData')['savings']);
    }

    public function test_net_worth_chart_data_includes_entries_within_last_12_months(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-01-10',
            'assets' => '10000.00',
            'liabilities' => '2000.00',
            'net_worth' => '8000.00',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $netWorthData = $testable->get('netWorthChartData');
        $this->assertCount(1, $netWorthData['labels']);
        $this->assertEqualsWithDelta(8000.0, $netWorthData['netWorth'][0], PHP_FLOAT_EPSILON);
    }

    public function test_net_worth_snapshots_follow_the_selected_report_range(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();

        foreach (['2023-06-30', '2023-07-01', '2024-03-31', '2024-04-01', '2024-06-10'] as $date) {
            NetWorthEntry::factory()->for($user)->create(['date' => $date]);
        }

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);
        $this->assertSame(['Jul 01, 2023', 'Mar 31, 2024', 'Apr 01, 2024', 'Jun 10, 2024'], $testable->get('netWorthChartData')['labels']);

        $testable->set('range', '3_months')->assertDispatched('reports-chart-data');
        $this->assertSame(['Apr 01, 2024', 'Jun 10, 2024'], $testable->get('netWorthChartData')['labels']);

        $testable->set('range', 'ytd');
        $this->assertSame(['Mar 31, 2024', 'Apr 01, 2024', 'Jun 10, 2024'], $testable->get('netWorthChartData')['labels']);

        $testable->set('range', '12_months');
        $this->assertCount(4, $testable->get('netWorthChartData')['labels']);
    }

    public function test_net_worth_empty_state_updates_when_selected_range_has_no_snapshots(): void
    {
        Carbon::setTestNow('2024-06-15');
        $user = User::factory()->create();
        NetWorthEntry::factory()->for($user)->create(['date' => '2024-01-10']);

        Livewire::actingAs($user)->test(ReportsHub::class)
            ->set('range', '3_months')
            ->assertSee('No snapshots in this range.')
            ->assertDontSeeHtml('<canvas id="netWorthChart"')
            ->set('range', '12_months')
            ->assertSeeHtml('<canvas id="netWorthChart"');
    }

    public function test_net_worth_chart_data_excludes_entries_older_than_12_months(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        // Clearly outside the 12-month window
        NetWorthEntry::factory()->for($user)->create([
            'date' => '2022-01-01',
            'assets' => '1000.00',
            'liabilities' => '0.00',
            'net_worth' => '1000.00',
        ]);

        // Within the 12-month window
        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-05-01',
            'assets' => '9000.00',
            'liabilities' => '0.00',
            'net_worth' => '9000.00',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $netWorthData = $testable->get('netWorthChartData');
        $this->assertCount(1, $netWorthData['labels']);
        $this->assertEqualsWithDelta(9000.0, $netWorthData['netWorth'][0], PHP_FLOAT_EPSILON);
        $this->assertNotContains(1000.0, $netWorthData['netWorth']);
    }

    public function test_net_worth_chart_data_does_not_include_other_users_entries(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        NetWorthEntry::factory()->for($otherUser)->create([
            'date' => '2024-05-01',
            'net_worth' => '99999.00',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $netWorthData = $testable->get('netWorthChartData');
        $this->assertEmpty($netWorthData['labels']);
        $this->assertEmpty($netWorthData['netWorth']);
    }

    public function test_net_worth_chart_data_is_ordered_by_date_ascending(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-05-01',
            'assets' => '5000.00',
            'liabilities' => '0.00',
            'net_worth' => '5000.00',
        ]);

        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-02-01',
            'assets' => '3000.00',
            'liabilities' => '0.00',
            'net_worth' => '3000.00',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $netWorthData = $testable->get('netWorthChartData');
        $this->assertEqualsWithDelta(3000.0, $netWorthData['netWorth'][0], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(5000.0, $netWorthData['netWorth'][1], PHP_FLOAT_EPSILON);
    }

    public function test_net_worth_chart_data_label_format_is_month_day_year(): void
    {
        Carbon::setTestNow('2024-06-15');

        $user = User::factory()->create();

        NetWorthEntry::factory()->for($user)->create([
            'date' => '2024-03-22',
            'assets' => '4000.00',
            'liabilities' => '0.00',
            'net_worth' => '4000.00',
        ]);

        $testable = Livewire::actingAs($user)->test(ReportsHub::class);

        $netWorthData = $testable->get('netWorthChartData');
        $this->assertSame('Mar 22, 2024', $netWorthData['labels'][0]);
    }

    public function test_empty_reports_render_fallback_content_instead_of_blank_canvases(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ReportsHub::class)
            ->assertSee('No transactions in this range.')
            ->assertSee('No snapshots in this range.')
            ->assertSee('View monthly cash flow data')
            ->assertDontSeeHtml('<canvas id="netWorthChart"');
    }
}
