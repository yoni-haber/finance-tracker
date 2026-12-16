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
