<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Livewire\Concerns\InteractsWithSelectedPeriod;
use App\Models\BankStatementImport;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\BudgetProgress;
use App\Support\CashFlowSeries;
use App\Support\Money;
use App\Support\MonthlyFlow;
use App\Support\PlannedPayments;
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

        $transactions = TransactionReport::projectedForMonth($userId, $this->periodMonth, $this->periodYear);

        $totals = MonthlyFlow::totals($transactions);
        $actuals = MonthlyFlow::totals($transactions->where('date', '<=', today()->endOfDay()));
        $income = Money::fromPennies($totals['income']);

        $spendingTransactions = $transactions->filter(
            fn (Transaction $transaction): bool => $this->expenseTreatment($transaction) === Category::TREATMENT_SPENDING,
        );
        $spending = Money::fromPennies($totals['spending']);
        $invested = Money::fromPennies($totals['invested']);
        $savings = Money::fromPennies($totals['savings']);

        $budgets = Budget::with('category.children')
            ->where('user_id', $userId)
            ->where('month', $this->periodMonth)
            ->where('year', $this->periodYear)
            ->get();

        $budgetSummaries = BudgetProgress::forPeriod($budgets, $transactions, $this->periodMonth, $this->periodYear);

        // Build a category-id -> parent identity map for the spending rollup.
        // Subcategory amounts are grouped under their parent's name.
        $categoryParents = Category::forUser($userId)
            ->with('parent:id,name')
            ->get()
            ->mapWithKeys(fn (Category $category): array => [
                $category->id => [
                    'id' => $category->parent ? $category->parent->id : $category->id,
                    'name' => $category->parent ? $category->parent->name : $category->name,
                ],
            ]);

        $enumerable = $this->categoryTotals($spendingTransactions, Transaction::TYPE_EXPENSE, $categoryParents)
            ->filter(fn (array $item): bool => Money::normalize($item['total']) > 0 || Money::normalize($item['actual']) > 0)
            ->sortByDesc(fn (array $item): int => Money::normalize($item['total']))
            ->values();

        $trend = CashFlowSeries::endingAt($userId, $this->periodMonth, $this->periodYear, 6);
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
                ->whereYear('date', $this->periodYear)
                ->whereMonth('date', $this->periodMonth)
                ->whereDate('date', '<=', today())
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
            'spendingCategoryBreakdown' => $enumerable,
            'recentTransactions' => $recentTransactions,
            'upcomingPayments' => PlannedPayments::nextTwelveMonths($userId)->take(3),
        ]);
    }

    private function expenseTreatment(Transaction $transaction): string
    {
        return $transaction->category?->effectiveExpenseTreatment() ?? Category::TREATMENT_SPENDING;
    }

    /**
     * @param Collection<int, Transaction> $transactions
     * @param Collection<int, array{id: int, name: string}> $categoryParents
     * @return Enumerable<int, array{category: string, category_id: int|null, type: string, total: string, actual: string}>
     */
    private function categoryTotals(Collection $transactions, string $type, Collection $categoryParents): Enumerable
    {
        return $transactions
            ->groupBy(function (Transaction $transaction) use ($categoryParents): int|string {
                if (!$transaction->category_id) {
                    return 'Uncategorised';
                }

                // Roll subcategory amounts up to the parent category ID.
                return $categoryParents->get($transaction->category_id)['id'] ?? $transaction->category_id;
            })
            ->map(function (Collection $items, int|string $category) use ($type, $categoryParents): array {
                $firstTransaction = $items->first();
                assert($firstTransaction instanceof Transaction);

                $categoryDetails = $firstTransaction->category_id
                    ? $categoryParents->get($firstTransaction->category_id)
                    : null;

                return [
                    'category' => $categoryDetails['name'] ?? 'Uncategorised',
                    'category_id' => is_int($category) ? $category : null,
                    'type' => $type,
                    'total' => Money::fromPennies($items->sum(TransactionImpact::expensePennies(...))),
                    'actual' => Money::fromPennies($items->where('date', '<=', today()->endOfDay())->sum(TransactionImpact::expensePennies(...))),
                ];
            })->values();
    }
}
