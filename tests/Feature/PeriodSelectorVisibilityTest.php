<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PeriodSelectorVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_titles_and_actions_are_available_without_generic_introductions(): void
    {
        $this->actingAs(User::factory()->create());

        foreach ([
            'transactions' => ['+ New transaction', 'Find, review, and add'],
            'budgets' => ['+ New budget', 'Keep an eye on spending limits'],
            'categories' => ['+ New category', 'Give every transaction a useful place'],
            'net-worth' => ['+ New snapshot', 'Record a snapshot to see how'],
        ] as $route => [$action, $intro]) {
            $this->get(route($route))->assertOk()->assertSee($action)->assertDontSee($intro);
        }
    }

    public function test_period_selector_is_visible_only_on_period_driven_pages(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach (['dashboard', 'transactions', 'budgets', 'reports'] as $route) {
            $this->get(route($route))->assertOk()->assertSeeHtml('aria-label="Previous month"');
        }

        $this->get(route('dashboard'))->assertSeeHtmlInOrder([
            today()->format('F Y') . ' overview',
            'aria-label="Previous month"',
        ]);

        foreach (['categories', 'net-worth', 'statements.import', 'upcoming-payments'] as $route) {
            $this->get(route($route))->assertOk()->assertDontSeeHtml('aria-label="Previous month"');
        }
    }
}
