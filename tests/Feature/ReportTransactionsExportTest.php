<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ReportTransactionsExportTest extends TestCase
{
    use RefreshDatabase;

    private const string HEADER = "date,transaction_id,type,amount_gbp,category_id,category,parent_category_id,parent_category,expense_treatment,entry_status\n";

    public function test_export_is_scoped_to_the_user_and_completed_months_and_omits_notes(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 15)->startOfDay());
        $user = User::factory()->create();
        $parent = Category::factory()->for($user)->expense()->create([
            'name' => '=food', 'expense_treatment' => Category::TREATMENT_SPENDING,
        ]);
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Groceries - weekly', 'parent_id' => $parent->id]);
        $last = Transaction::factory()->for($user)->for($category)->create([
            'type' => 'expense', 'amount' => '40.20', 'date' => '2026-05-31', 'description' => 'private note',
        ]);
        $first = Transaction::factory()->for($user)->create([
            'type' => 'income', 'category_id' => null, 'amount' => '2100.00', 'date' => '2026-04-01',
        ]);
        $uncategorised = Transaction::factory()->for($user)->create([
            'type' => 'expense', 'category_id' => null, 'amount' => '10.00', 'date' => '2026-04-15',
        ]);
        Transaction::factory()->for($user)->create(['category_id' => null, 'date' => '2026-03-31']);
        Transaction::factory()->for($user)->create(['category_id' => null, 'date' => '2026-06-01']);
        Transaction::factory()->create(['category_id' => null, 'date' => '2026-04-10']);

        $testResponse = $this->actingAs($user)
            ->get(route('reports.transactions.export', ['range' => '3_months']))
            ->assertOk()->assertDownload('transactions-recorded-through-2026-05.csv')
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private');
        $testResponse->assertStreamedContent(self::HEADER
            . "2026-04-01,{$first->id},income,2100.00,,,,,,recorded\n"
            . "2026-04-15,{$uncategorised->id},expense,10.00,,,,,spending,recorded\n"
            . "2026-05-31,{$last->id},expense,40.20,{$category->id},\"Groceries - weekly\",{$parent->id},'=food,spending,recorded\n");
    }

    public function test_schedule_mode_exports_occurrences_and_respects_skipped_dates(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 15)->startOfDay());
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->expense()->create([
            'name' => 'ISA', 'expense_treatment' => Category::TREATMENT_INVESTMENT,
        ]);
        $plan = Transaction::factory()->for($user)->for($category)->create([
            'type' => 'expense', 'amount' => '75.00', 'date' => '2026-03-31', 'is_recurring' => true, 'frequency' => 'monthly',
        ]);
        $plan->occurrenceExceptions()->create(['date' => '2026-05-31']);

        $this->actingAs($user)
            ->get(route('reports.transactions.export', ['range' => '3_months', 'mode' => 'projected']))
            ->assertDownload('transactions-projected-through-2026-05.csv')
            ->assertStreamedContent(self::HEADER . "2026-04-30,{$plan->id},expense,75.00,{$category->id},ISA,,,investment,recurring_schedule\n");
    }

    public function test_january_year_to_date_download_has_only_headers(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 15)->startOfDay());
        $user = User::factory()->create();
        Transaction::factory()->for($user)->create(['category_id' => null, 'date' => '2026-01-07']);

        $this->actingAs($user)->get(route('reports.transactions.export', ['range' => 'ytd']))->assertStreamedContent(self::HEADER);
    }

    public function test_export_requires_login_and_rejects_unrecognised_filters(): void
    {
        $this->get(route('reports.transactions.export'))->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->get(route('reports.transactions.export', ['range' => 'all']))->assertNotFound();
        $this->get(route('reports.transactions.export', ['mode' => 'confirmed']))->assertNotFound();
        $this->get(route('reports.transactions.export', ['range' => ['ytd']]))->assertNotFound();
    }
}
