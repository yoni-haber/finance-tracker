<?php

declare(strict_types=1);

namespace App\Livewire\Budgets;

use App\Livewire\Concerns\InteractsWithSelectedPeriod;
use App\Models\Budget;
use App\Models\Category;
use App\Support\BudgetProgress;
use App\Support\Money;
use App\Support\TransactionReport;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Budgets')]
class BudgetManager extends Component
{
    use InteractsWithSelectedPeriod;

    public ?int $category_id = null;

    public string $newCategoryName = '';

    public string $newCategoryTreatment = Category::TREATMENT_SPENDING;

    public int $month;

    public int $year;

    public string $amount = '';

    public ?int $budgetId = null;

    public ?int $filterCategory = null;

    public ?int $deletingBudgetId = null;

    public string $deletingBudgetLabel = '';

    public function mount(): void
    {
        $selectedPeriod = $this->selectedPeriod();
        $this->month = $selectedPeriod->month;
        $this->year = $selectedPeriod->year;
    }

    public function render(): View
    {
        $userId = (int) Auth::id();

        $budgets = Budget::with('category.children')
            ->where('user_id', $userId)
            ->where('month', $this->periodMonth)
            ->where('year', $this->periodYear)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get();

        $transactions = $budgets->isEmpty()
            ? collect()
            : TransactionReport::projectedForMonth($userId, $this->periodMonth, $this->periodYear);
        $budgetSummaries = BudgetProgress::forPeriod($budgets, $transactions, $this->periodMonth, $this->periodYear);
        $budgetRows = $budgets->map(function (Budget $budget, int $index) use ($budgetSummaries): array {
            $summary = $budgetSummaries->get($index);
            assert($summary !== null);

            return ['budget' => $budget, 'summary' => $summary];
        })->sort(fn (array $a, array $b): int => BudgetProgress::compare($a['summary'], $b['summary']))->values();
        $spendingSummaries = $budgetSummaries->reject(fn (array $summary): bool => $summary['isInvestment']);
        $investmentSummaries = $budgetSummaries->filter(fn (array $summary): bool => $summary['isInvestment']);
        $budgetTotals = [
            'planned' => $spendingSummaries->sum(fn (array $summary): int => Money::normalize($summary['budget'])),
            'spent' => $spendingSummaries->sum(fn (array $summary): int => Money::normalize($summary['actual'])),
            'projected' => $spendingSummaries->sum(fn (array $summary): int => Money::normalize($summary['projected'])),
        ];
        $budgetTotals['remaining'] = $budgetTotals['planned'] - $budgetTotals['spent'];
        $investmentTotals = [
            'target' => $investmentSummaries->sum(fn (array $summary): int => Money::normalize($summary['budget'])),
            'invested' => $investmentSummaries->sum(fn (array $summary): int => Money::normalize($summary['actual'])),
            'projected' => $investmentSummaries->sum(fn (array $summary): int => Money::normalize($summary['projected'])),
        ];
        $investmentTotals['toGoal'] = max(0, $investmentTotals['target'] - $investmentTotals['invested']);

        if ($this->filterCategory) {
            $budgets = $budgets->where('category_id', $this->filterCategory)->values();
            $budgetRows = $budgetRows->where('budget.category_id', $this->filterCategory)->values();
        }

        // Spending limits and investment goals use expense parent categories.
        $categories = Category::forUser($userId)
            ->expense()
            ->parents()
            ->whereIn('expense_treatment', [Category::TREATMENT_SPENDING, Category::TREATMENT_INVESTMENT])
            ->orderBy('name')
            ->get();

        $editingBudgetRow = $this->budgetId
            ? $budgetRows->first(fn (array $row): bool => $row['budget']->id === $this->budgetId)
            : null;

        $period = $this->selectedPeriod();

        return view('livewire.budgets.manager', [
            'budgets' => $budgets,
            'budgetSummaries' => $budgetSummaries,
            'budgetRows' => $budgetRows,
            'budgetTotals' => $budgetTotals,
            'investmentTotals' => $investmentTotals,
            'editingBudgetSummary' => $editingBudgetRow['summary'] ?? null,
            'editingBudgetCategoryId' => $editingBudgetRow['budget']->category_id ?? null,
            'categories' => $categories,
            'periodLabel' => $period->label(),
            'previousPeriodLabel' => $period->previous()->label(),
            'showActual' => !$period->startOfMonth()->isFuture(),
            'showProjected' => !$period->startOfMonth()->endOfMonth()->isPast(),
        ]);
    }

    public function createCategory(): void
    {
        $this->newCategoryName = trim($this->newCategoryName);
        $this->validate([
            'newCategoryName' => ['required', 'string', 'max:255', Rule::unique('categories', 'name')
                ->where('user_id', Auth::id())->where('type', 'expense')->whereNull('parent_id')],
            'newCategoryTreatment' => ['required', Rule::in([Category::TREATMENT_SPENDING, Category::TREATMENT_INVESTMENT])],
        ], [], ['newCategoryName' => 'category name']);

        $category = Category::create([
            'user_id' => Auth::id(),
            'type' => 'expense',
            'name' => $this->newCategoryName,
            'expense_treatment' => $this->newCategoryTreatment,
        ]);
        $this->category_id = $category->id;
        $this->resetValidation();
    }

    public function save(): void
    {
        $data = $this->validate($this->rules(), ['category_id.required' => 'Choose a category for this budget.']);
        $data['user_id'] = Auth::id();

        if ($this->budgetExists($data)) {
            $this->addError('save', 'A budget for this category, month, and year already exists.');

            return;
        }

        if ($this->budgetId) {
            $budget = Budget::where('user_id', $data['user_id'])->find($this->budgetId);

            if (!$budget) {
                $this->addError('save', 'Budget not found.');

                return;
            }

            $budget->update($data);
        } else {
            Budget::create($data);
        }

        $this->resetForm();
        session()->flash('status', 'Budget saved.');
        $this->dispatch('close-budget-modal');
    }

    public function openModal(): void
    {
        $this->resetForm();
        $this->category_id = $this->filterCategory;
        $this->month = $this->periodMonth;
        $this->year = $this->periodYear;
        $this->dispatch('open-budget-modal');
    }

    public function edit(int $budgetId): void
    {
        $budget = Budget::where('user_id', Auth::id())->findOrFail($budgetId);
        $this->resetValidation();
        $this->budgetId = $budget->id;
        $this->category_id = $budget->category_id;
        $this->month = $budget->month;
        $this->year = $budget->year;
        $this->amount = (string) $budget->amount;

        $this->dispatch('open-budget-modal');
    }

    public function confirmDelete(int $budgetId): void
    {
        $budget = Budget::with('category')
            ->where('user_id', Auth::id())
            ->findOrFail($budgetId);

        $this->deletingBudgetId = $budget->id;
        $this->deletingBudgetLabel = sprintf(
            '%s for %s %d',
            $budget->category->name,
            now()->startOfYear()->month($budget->month)->format('F'),
            $budget->year,
        );
        $this->dispatch('open-delete-budget-modal');
    }

    public function delete(): void
    {
        if (!$this->deletingBudgetId) {
            return;
        }

        Budget::where('user_id', Auth::id())
            ->where('id', $this->deletingBudgetId)
            ->delete();

        $this->deletingBudgetId = null;
        $this->deletingBudgetLabel = '';
        session()->flash('status', 'Budget removed.');
        $this->dispatch('close-delete-budget-modal');
    }

    public function copyFromPreviousMonth(): void
    {
        $userId = (int) Auth::id();

        // Compute source period (one month before the selected period)
        $selectedPeriod = $this->selectedPeriod();
        $source = $selectedPeriod->previous();
        $sourceMonth = $source->month;
        $sourceYear = $source->year;

        $sourceBudgets = Budget::where('user_id', $userId)
            ->where('month', $sourceMonth)
            ->where('year', $sourceYear)
            ->get();

        if ($sourceBudgets->isEmpty()) {
            session()->flash('copy_status', 'No budgets found for ' .
                $source->label() .
                ' to copy.',
            );

            return;
        }

        // Category IDs that already have a budget in the target month
        $existingCategoryIds = Budget::where('user_id', $userId)
            ->where('month', $this->periodMonth)
            ->where('year', $this->periodYear)
            ->pluck('category_id')
            ->all();

        $copied = 0;
        $skipped = 0;

        foreach ($sourceBudgets as $sourceBudget) {
            if (in_array($sourceBudget->category_id, $existingCategoryIds)) {
                $skipped++;

                continue;
            }

            Budget::create([
                'user_id' => $userId,
                'category_id' => $sourceBudget->category_id,
                'month' => $this->periodMonth,
                'year' => $this->periodYear,
                'amount' => $sourceBudget->amount,
            ]);

            $copied++;
        }

        $targetLabel = $selectedPeriod->label();
        $sourceLabel = $source->label();

        $message = sprintf('Copied %d budget(s) from %s to %s.', $copied, $sourceLabel, $targetLabel);
        if ($skipped > 0) {
            $message .= sprintf(' %d skipped (already existed).', $skipped);
        }

        session()->flash('copy_status', $message);
    }

    public function resetForm(): void
    {
        $this->budgetId = null;
        $this->category_id = null;
        $this->reset('newCategoryName', 'newCategoryTreatment');
        $this->amount = '';

        $this->resetValidation();
        $this->resetErrorBag();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function budgetExists(array $data): bool
    {
        return Budget::where('user_id', $data['user_id'])
            ->where('category_id', $data['category_id'])
            ->where('month', $data['month'])
            ->where('year', $data['year'])
            ->when($this->budgetId, fn ($query) => $query->where('id', '!=', $this->budgetId))
            ->exists();
    }

    /**
     * @return array<string, array<int, Closure|Exists|string>>
     */
    private function rules(): array
    {
        return [
            'category_id' => [
                'required',
                Rule::exists('categories', 'id')
                    ->where('user_id', Auth::id())
                    ->where('type', 'expense')
                    ->whereNull('parent_id'),
                function ($attribute, $value, $fail): void {
                    if ($value && !Category::forUser((int) Auth::id())
                        ->whereKey($value)
                        ->whereIn('expense_treatment', [Category::TREATMENT_SPENDING, Category::TREATMENT_INVESTMENT])
                        ->exists()) {
                        $fail('Budgets can only be created for Spending or Investment categories.');
                    }
                },
            ],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'amount' => [
                'required', 'numeric', 'min:0',
                function ($attribute, $value, $fail): void {
                    $category = $this->category_id
                        ? Category::forUser((int) Auth::id())->find($this->category_id)
                        : null;
                    if ($category?->effectiveExpenseTreatment() === Category::TREATMENT_INVESTMENT
                        && is_numeric($value) && Money::normalize($value) <= 0) {
                        $fail('Investment goals must be greater than zero.');
                    }
                },
            ],
        ];
    }
}
