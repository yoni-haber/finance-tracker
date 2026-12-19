<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Support\TransactionSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TransactionSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_current_page_is_replicated_with_stable_ties_and_skipped_dates(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 31));
        $user = User::factory()->create();
        $series = $user->transactions()->createMany(array_fill(0, 3, [
            'description' => 'Gym', 'type' => 'expense', 'amount' => '1.00', 'date' => '2025-01-31',
            'is_recurring' => true, 'frequency' => 'monthly',
        ]));
        $series[0]->occurrenceExceptions()->create(['date' => '2025-12-31']);
        $replicas = 0;
        Transaction::replicating(static function () use (&$replicas): void {
            $replicas++;
        });

        $first = TransactionSearch::paginate($user->id, 'Gym', null, null, null, null, 1);
        $this->assertSame(38, $first->total());
        $this->assertSame(20, $replicas);
        $this->assertSame(20, $first->perPage());
        $this->assertSame(2, $first->lastPage());
        $this->assertSame($series->pluck('id')->reverse()->values()->all(), $first->getCollection()->take(3)->pluck('id')->all());
        $second = TransactionSearch::paginate($user->id, 'Gym', null, null, null, null, 2);
        $this->assertCount(18, $second);
        $this->assertSame('2025-06-30', $second->items()[0]->date->toDateString());
        $this->assertSame('2025-01-31', $second->items()[17]->date->toDateString());
    }
}
