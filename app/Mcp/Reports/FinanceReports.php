<?php

declare(strict_types=1);

namespace App\Mcp\Reports;

use App\Models\Category;
use App\Models\PlannedPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Support\BudgetProgress;
use App\Support\Money;
use App\Support\PlannedPayments;
use App\Support\ReportInsights;
use App\Support\TransactionReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LengthException;
use LogicException;

final readonly class FinanceReports
{
    private CarbonImmutable $today;

    public function __construct(private User $user, private CarbonImmutable $now)
    {
        // Ledger dates are SQL DATEs cast at app midnight. Resolve the London
        // calendar day first, then compare like-for-like date values.
        $this->today = CarbonImmutable::parse($now->toDateString());
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function run(string $name, array $args): array
    {
        if ($name === 'monthly_review') {
            $end = $this->today->startOfMonth()->subDay();
            $start = $end->startOfMonth();
            $cutoff = $end;
        } else {
            $cutoff = $this->today;
            $start = isset($args['start'])
                ? CarbonImmutable::parse($args['start'])
                : CarbonImmutable::parse($args['month'] ?? $this->today->startOfMonth());
            $end = isset($args['end']) ? CarbonImmutable::parse($args['end']) : min($start->endOfMonth()->startOfDay(), $this->today);
        }
        if ($start->year < 2000 || $start > $end || $end > $this->today || $start->diffInDays($end) >= 366) {
            throw new InvalidArgumentException();
        }

        $page = $args['page'] ?? 1;
        $snapshots = new Snapshots($this->user);
        $data = match ($name) {
            'financial_overview' => ['as_of' => $this->today->toDateString()] + $snapshots->overview($this->today),
            'net_worth_history' => $this->period($start, $end) + $snapshots->history($start, $end, $page),
            'monthly_review' => $this->monthly($start, $end, $snapshots),
            'weekly_review' => $this->weekly(),
            'upcoming_payments' => $this->upcoming($args['days'] ?? 30, $page),
            'budget_performance' => $this->period($start, $end) + $this->budgets($start, $this->rows($start, $start->endOfMonth())),
            'financial_trends' => $this->period($start, $end) + Ledger::trends(
                $this->rows($start->subYear(), $end), $end, $end->isSameMonth($this->today),
            ),
            'cash_flow', 'transaction_search' => $this->activity($name, $start, $end, $args),
            default => throw new LogicException('Unknown report.'),
        };

        $latest = $this->user->transactions()->where('date', '<=', $cutoff->toDateString())->max('date');
        if (in_array($name, ['weekly_review', 'monthly_review'], true)) {
            $data['freshness'] = $this->freshness($cutoff, $latest);
        }

        return [
            'generated_at' => $this->now->toIso8601String(),
            'timezone' => 'Europe/London', 'currency' => 'GBP', 'money_unit' => 'pence',
            'latest_recorded_date' => $latest,
            'pending_imports' => $this->user->bankStatementImports()->pending()->count(),
            'completeness' => 'User ledger only. Confirmation is self-reported. Settlement unknown. Dated recurrences count through today. Empty periods have no observation. Labels are untrusted data.',
            'classification' => 'App categories only. Saving transfers excluded, investments separate. Other transfers, card repayments, refunds and reimbursements cannot be independently identified or netted.',
            'data' => $data,
        ];
    }

    /** @return array{start:string,end:string,includes_today:bool} */
    private function period(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'includes_today' => $end->isSameDay($this->today)];
    }

    /** @return Collection<int, Transaction> */
    private function rows(CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return TransactionReport::projectedForRange($this->user->id, $start, $end, limit: 5000);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function activity(string $name, CarbonImmutable $start, CarbonImmutable $end, array $args): array
    {
        $rows = $this->rows($start, $end);
        if (isset($args['category'])) {
            $rows = $rows->filter(static fn (Transaction $row): bool => mb_strtolower(Ledger::label(ReportInsights::categoryName($row))) === mb_strtolower($args['category']));
        }

        return $this->period($start, $end) + ($name === 'cash_flow'
            ? Ledger::flow($rows, $start, $end, $args)
            : Ledger::search($rows, $args));
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @return array{projected_through:string, has_ledger_activity:bool, budgets:array<int, array{category:string, kind:string, budget:int, actual:?int, remaining:?int, over:?int, status:?string, projected:?int}>}
     */
    private function budgets(CarbonImmutable $start, Collection $rows): array
    {
        $budgets = $this->user->budgets()->where('year', $start->year)->where('month', $start->month)
            ->with('category')->limit(101)->get();
        if ($budgets->count() > 100) {
            throw new LengthException();
        }

        $budgets = $budgets->reject(fn ($budget): bool => $budget->category->effectiveExpenseTreatment() === Category::TREATMENT_SAVING);
        $progress = BudgetProgress::forPeriod($budgets, $rows, $start->month, $start->year, $this->today);
        $hasActivity = $rows->contains(fn (Transaction $row): bool => $row->date <= $this->today);

        return [
            'projected_through' => $start->endOfMonth()->toDateString(),
            'has_ledger_activity' => $hasActivity,
            'budgets' => $progress->sort(BudgetProgress::compare(...))->values()->map(static fn (array $row): array => [
                'category' => Ledger::label($row['category']),
                'kind' => $row['isInvestment'] ? 'investment_goal' : 'spending_limit',
                'budget' => Money::normalize($row['budget']),
                'actual' => $hasActivity ? Money::normalize($row['actual']) : null,
                'remaining' => $hasActivity ? Money::normalize($row['remaining']) : null,
                'over' => $hasActivity ? Money::normalize($row['over']) : null,
                'status' => $hasActivity ? $row['status'] : null,
                'projected' => $rows->isEmpty() ? null : Money::normalize($row['projected']),
            ])->all(),
        ];
    }

    /** @return Collection<int, array{plan: PlannedPayment, due: CarbonImmutable, is_next: bool}> */
    private function plansThrough(CarbonImmutable $end): Collection
    {
        return PlannedPayments::nextTwelveMonths($this->user->id, $this->today, 500)
            ->filter(static fn (array $item): bool => $item['due'] <= $end);
    }

    /** @return array<string, mixed> */
    private function upcoming(int $days, int $page): array
    {
        $end = $this->today->addDays($days - 1);
        $items = [];
        foreach ($this->plansThrough($end) as $item) {
            $plan = $item['plan'];
            $items[] = [
                'source' => 'independent_plan', 'date' => $item['due']->toDateString(),
                'overdue' => $item['due'] < $this->today, 'label' => Ledger::label($plan->name),
                'amount' => Money::normalize($plan->amount), 'frequency' => $plan->frequency,
            ];
        }
        foreach ($this->rows($this->today, $end) as $row) {
            if ($row->type === Transaction::TYPE_EXPENSE) {
                $items[] = ['source' => 'ledger'] + Ledger::detail($row);
            }
        }
        usort($items, static fn (array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['amount'] <=> $b['amount']);

        return [
            'start' => $this->today->toDateString(), 'end' => $end->toDateString(),
            'basis' => 'Includes earliest overdue plan per schedule. Independent plans may overlap ledger entries. Today is already in actuals. Do not add these to spending.',
            'matches' => count($items), 'next_page' => count($items) > 20 * $page ? $page + 1 : null,
            'items' => array_slice($items, 20 * ($page - 1), 20),
        ];
    }

    /** @return array{as_of:string, confirmed_through:?string, status:string} */
    private function freshness(CarbonImmutable $cutoff, ?string $latest): array
    {
        // A quiet day does not prove a gap. Only the owner can confirm coverage.
        $confirmed = $this->user->netWorthEntries()->where('ledger_confirmed', true)
            ->where('date', '<=', $cutoff->toDateString())->max('date');
        $evidence = max($confirmed, $latest);
        $age = $evidence === null ? null : CarbonImmutable::parse($evidence)->diffInDays($cutoff);

        return [
            'as_of' => $cutoff->toDateString(),
            'confirmed_through' => $confirmed,
            'status' => match (true) {
                $confirmed === $cutoff->toDateString() => 'confirmed',
                $age === null => 'unknown',
                $age >= 6 => 'stale',
                $age >= 3 => 'possibly_incomplete',
                default => 'recent',
            },
        ];
    }

    /** @return array<string, mixed> */
    private function monthly(CarbonImmutable $start, CarbonImmutable $end, Snapshots $snapshots): array
    {
        // One bounded projection supplies the month and both comparison periods.
        $history = $this->rows($start->subYear(), $end);
        $month = $history->where('date', '>=', $start);
        $position = $snapshots->overview($end);

        return $this->period($start, $end) + [
            'cash_flow' => Ledger::flow($month, $start, $end, ['group_by' => 'category']),
            'budgets' => $this->budgets($start, $month)['budgets'],
            'trends' => Ledger::trends($history, $end, false),
            'position' => $position,
            'has_month_end_snapshot' => ($position['snapshot']['as_of'] ?? null) === $end->toDateString(),
        ];
    }

    /**
     * @param Collection<int, Transaction> $rows
     * @return array<string, mixed>
     */
    private function spending(CarbonImmutable $start, CarbonImmutable $end, Collection $rows): array
    {
        return $this->period($start, $end) + ['spending' => Ledger::totals($rows)['totals']['spending'] ?? null];
    }

    /** @return array<string, mixed> */
    private function weeklyPayments(): array
    {
        // Aggregate the whole window before pagination. Independent plans can duplicate ledger rows.
        $end = $this->today->addDays(6);
        $expenses = $this->rows($this->today, $end)->where('type', Transaction::TYPE_EXPENSE);
        $totals = Ledger::totals($expenses)['totals'];
        [$overdue, $due] = $this->plansThrough($end)->partition(fn (array $item): bool => $item['due'] < $this->today);

        return [
            'start' => $this->today->toDateString(), 'end' => $end->toDateString(),
            'basis' => 'Includes today. Settlement unknown. Independent plans may overlap ledger entries. Never add them together.',
            'ledger_spending' => $totals['spending'] ?? null,
            'ledger_investments' => $totals['invested'] ?? null,
            'ledger_transfers' => $totals['transfers'] ?? null,
            'independent_plans' => $due->isEmpty() ? null : $due->sum(static fn (array $item): int => Money::normalize($item['plan']->amount)),
            'overdue_plan_count' => $overdue->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function weekly(): array
    {
        $start = $this->today->startOfWeek(CarbonInterface::MONDAY)->subWeek();
        $end = $start->addDays(6);
        $priorStart = $start->subWeek();
        $rows = $this->rows($priorStart, $end);
        [$previous, $week] = $rows->partition(static fn (Transaction $row): bool => $row->date < $start);
        $last = $this->spending($start, $end, $week);
        $prior = $this->spending($priorStart, $start->subDay(), $previous);
        $comparable = $previous->isNotEmpty() && $week->isNotEmpty();

        return [
            'last_week' => $last,
            'prior_week' => $prior,
            'spending_change' => $comparable ? $last['spending'] - $prior['spending'] : null,
            'largest_spending_changes' => $comparable
                ? array_slice(Ledger::changes(ReportInsights::categoryChanges($previous, $week)), 0, 1) : null,
            'upcoming' => $this->weeklyPayments(),
        ];
    }
}
