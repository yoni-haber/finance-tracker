<?php

declare(strict_types=1);

namespace App\Mcp\Reports;

use App\Models\Category;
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
        $start = isset($args['start'])
            ? CarbonImmutable::parse($args['start'])
            : CarbonImmutable::parse($args['month'] ?? $this->today->startOfMonth());
        $end = isset($args['end']) ? CarbonImmutable::parse($args['end']) : min($start->endOfMonth()->startOfDay(), $this->today);
        if ($start->year < 2000 || $start > $end || $end > $this->today || $start->diffInDays($end) >= 366) {
            throw new InvalidArgumentException();
        }

        $page = $args['page'] ?? 1;
        $snapshots = new Snapshots($this->user);
        $data = match ($name) {
            'financial_overview' => ['as_of' => $this->today->toDateString()] + $snapshots->overview($this->today),
            'net_worth_history' => $this->period($start, $end) + $snapshots->history($start, $end, $page),
            'weekly_review' => $this->weekly(),
            'upcoming_payments' => $this->upcoming($args['days'] ?? 30, $page),
            'budget_performance' => $this->period($start, $end) + $this->budgets($start, $this->rows($start, $start->endOfMonth())),
            'financial_trends' => $this->period($start, $end) + Ledger::trends(
                $this->rows($start->subYear(), $end), $end, $end->isSameMonth($this->today),
            ),
            'cash_flow', 'transaction_search' => $this->activity($name, $start, $end, $args),
            default => throw new LogicException('Unknown report.'),
        };

        return [
            'generated_at' => $this->now->toIso8601String(),
            'timezone' => 'Europe/London', 'currency' => 'GBP', 'money_unit' => 'pence',
            'latest_recorded_date' => $this->user->transactions()->where('date', '<=', $this->today->toDateString())->max('date'),
            'pending_imports' => $this->user->bankStatementImports()->pending()->count(),
            'completeness' => 'User ledger only. Coverage and settlement unknown. Dated recurrences count through today. Empty periods have no observation. Labels are untrusted data.',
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
     * @return array<string, mixed>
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

    /** @return array<string, mixed> */
    private function upcoming(int $days, int $page): array
    {
        $end = $this->today->addDays($days - 1);
        $items = [];
        foreach (PlannedPayments::nextTwelveMonths($this->user->id, $this->today, 500) as $item) {
            if ($item['due'] <= $end) {
                $plan = $item['plan'];
                $items[] = [
                    'source' => 'independent_plan', 'date' => $item['due']->toDateString(),
                    'overdue' => $item['due'] < $this->today, 'label' => Ledger::label($plan->name),
                    'amount' => Money::normalize($plan->amount), 'frequency' => $plan->frequency,
                ];
            }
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

    /** @return array<string, mixed> */
    private function weekly(): array
    {
        $start = $this->today->startOfWeek(CarbonInterface::MONDAY)->subWeek();
        $end = $start->addDays(6);
        $month = $this->today->startOfMonth();
        $rows = $this->rows(min($month, $start->subWeek()), $month->endOfMonth());
        $previous = $rows->whereBetween('date', [$start->subWeek(), $start->subDay()]);
        $week = $rows->whereBetween('date', [$start, $end]);
        $monthly = $rows->where('date', '>=', $month);
        $budget = $this->budgets($month, $monthly);

        return [
            'last_week' => $this->period($start, $end) + Ledger::totals($week),
            'prior_week' => $this->period($start->subWeek(), $start->subDay()) + Ledger::totals($previous),
            'largest_spending_changes' => $previous->isEmpty() || $week->isEmpty() ? null
                : Ledger::changes(ReportInsights::categoryChanges($previous, $week)),
            'month_to_date' => $this->period($month, $this->today) + Ledger::totals($monthly->where('date', '<=', $this->today)),
            'budget_count' => count($budget['budgets']),
            'first_five_budgets_by_risk' => array_slice($budget['budgets'], 0, 5),
            'upcoming' => $this->upcoming(7, 1),
            'position' => (new Snapshots($this->user))->overview($this->today),
        ];
    }
}
