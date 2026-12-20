<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Support\BudgetProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BudgetProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unused_budget_keeps_every_penny_of_its_limit(): void
    {
        $category = Category::factory()->expense()->create();
        $budget = Budget::factory()->for($category->user)->for($category)->create([
            'amount' => '123.45', 'month' => 12, 'year' => 2026,
        ]);

        $summary = BudgetProgress::forPeriod(collect([$budget]), collect(), 12, 2026)->sole();

        $this->assertSame('0.00', $summary['projected']);
        $this->assertSame(12345, $summary['projectedBalancePennies']);
    }

    public function test_projection_includes_month_end_but_excludes_next_months_expenses(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15));
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create();
        $budget = Budget::factory()->for($user)->for($category)->create(['amount' => 100, 'month' => 12, 'year' => 2026]);
        $expenses = $user->transactions()->createMany([
            ['category_id' => $category->id, 'type' => 'expense', 'amount' => 60, 'date' => '2026-12-15'],
            ['category_id' => $category->id, 'type' => 'expense', 'amount' => 40, 'date' => '2026-12-31'],
            ['category_id' => $category->id, 'type' => 'expense', 'amount' => 1, 'date' => '2027-01-01'],
        ]);

        $summary = BudgetProgress::forPeriod(collect([$budget->load('category.children')]), $expenses, 12, 2026)->sole();

        $this->assertSame('60.00', $summary['actual']);
        $this->assertSame('100.00', $summary['projected']);
        $this->assertFalse($summary['projectedOverspent']);
    }
}
