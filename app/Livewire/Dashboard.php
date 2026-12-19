<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\InteractsWithSelectedPeriod;
use App\Models\BankStatementImport;
use App\Models\Budget;
use App\Models\Transaction;
use App\Support\BudgetProgress;
use App\Support\CashFlowSeries;
use App\Support\Money;
use App\Support\MonthlyFlow;
use App\Support\PlannedPayments;
use App\Support\ReportInsights;
use App\Support\TransactionImpact;
use App\Support\TransactionReport;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Dashboard')]
class Dashboard extends Component
{
    use InteractsWithSelectedPeriod;

    public function render(): View
    {
        $userId = (int) Auth::id();
        $period = $this->selectedPeriod();
        $past = $period->startOfMonth()->endOfMonth()->isPast();
        $future = $period->startOfMonth()->isFuture();

        $month = $period->startOfMonth();
        $range = TransactionReport::projectedForRange($userId, $month->subMonths(5), $month->endOfMonth());
        $transactions = $range->where('date', '>=', $month);

        $totals = MonthlyFlow::totals($transactions);
        $actuals = MonthlyFlow::totals($transactions->where('date', '<=', today()->endOfDay()));
        $income = Money::fromPennies($totals['income']);

        $spendingTransactions = $transactions->filter(
            static fn (Transaction $transaction): bool => MonthlyFlow::metric($transaction) === 'spending',
        );
        $spending = Money::fromPennies($totals['spending']);
        $invested = Money::fromPennies($totals['invested']);
        $savings = Money::fromPennies($totals['savings']);

        $budgets = Budget::with('category')
            ->where('user_id', $userId)
            ->where('month', $this->periodMonth)
            ->where('year', $this->periodYear)
            ->get();

        $budgetSummaries = BudgetProgress::forPeriod($budgets, $transactions, $this->periodMonth, $this->periodYear);

        $breakdown = $this->categoryTotals($spendingTransactions)
            ->filter(fn (array $item): bool => Money::normalize($item['total']) > 0 || Money::normalize($item['actual']) > 0)
            ->sortByDesc(fn (array $item): int => Money::normalize($item['total']))
            ->values();

        $trend = CashFlowSeries::fromTransactions($range, $month, 6);
        $flaggedBudgets = $budgetSummaries
            ->filter(fn (array $row): bool => $row['isInvestment']
                ? $past && !$row['goalMet']
                : $row['projectedOverspent'] || in_array($row['status'], ['near', 'limit', 'over'], true))
            ->sort(BudgetProgress::compare(...));

        $pendingImports = BankStatementImport::forUser($userId)
            ->pending()
            ->latest()
            ->orderByDesc('id')
            ->get(['id', 'original_filename', 'status']);

        $recentTransactions = $future
            ? $transactions->sortBy('date')->take(5)->values()
            : Transaction::forUser($userId)
                ->with('category.parent')
                ->whereBetween('date', [$month->toDateString(), min($month->endOfMonth()->toDateString(), today()->toDateString())])
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit(5)
                ->get();

        $this->dispatch('dashboard-trend-updated', chartData: $trend);

        return view('livewire.dashboard', [
            'periodLabel' => $period->label(),
            'showActual' => !$future,
            'showProjected' => !$past,
            'actuals' => $actuals,
            'income' => $income,
            'spending' => $spending,
            'invested' => $invested,
            'savings' => $savings,
            'trend' => $trend,
            'uncategorisedCount' => $transactions->whereNull('category_id')->count(),
            'pendingImports' => $pendingImports,
            'budgetHighlights' => $flaggedBudgets->take(3)->values(),
            'flaggedBudgetCount' => $flaggedBudgets->count(),
            'budgetSummaries' => $budgetSummaries,
            'hasBudgets' => $budgets->isNotEmpty(),
            'spendingCategoryBreakdown' => $breakdown,
            'recentTransactions' => $recentTransactions,
            'upcomingPayments' => PlannedPayments::nextTwelveMonths($userId)->take(3),
        ]);
    }

    /**
     * @param Collection<int, Transaction> $transactions
     * @return Enumerable<int, array{category: string, category_id: int|null, type: string, total: string, actual: string}>
     */
    private function categoryTotals(Collection $transactions): Enumerable
    {
        return $transactions
            ->groupBy(ReportInsights::categoryId(...))
            ->map(static function (Collection $items, int $category): array {
                return [
                    'category' => ReportInsights::categoryName($items->first()),
                    'category_id' => $category === Transaction::FILTER_UNCATEGORISED ? null : $category,
                    'type' => Transaction::TYPE_EXPENSE,
                    'total' => Money::fromPennies($items->sum(TransactionImpact::expensePennies(...))),
                    'actual' => Money::fromPennies($items->where('date', '<=', today()->endOfDay())->sum(TransactionImpact::expensePennies(...))),
                ];
            })->values();
    }
}
