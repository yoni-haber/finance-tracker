<?php

declare(strict_types=1);

namespace App\Livewire\Transactions;

use App\Livewire\Concerns\InteractsWithSelectedPeriod;
use App\Livewire\PeriodSelector;
use App\Models\BankStatementImport;
use App\Models\Category;
use App\Models\Transaction;
use App\Support\Money;
use App\Support\MonthlyFlow;
use App\Support\SelectedPeriod;
use App\Support\TransactionEditor;
use App\Support\TransactionReport;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Transactions')]
class TransactionManager extends Component
{
    use InteractsWithSelectedPeriod;
    use WithPagination;

    #[Url(as: 'search', except: '')]
    public string $search = '';

    #[Url(as: 'scope', except: 'month')]
    public string $scope = 'month';

    #[Url(as: 'within', except: 'month')]
    public string $searchScope = 'month';

    #[Locked]
    public ?string $occurrenceDate = null;

    #[Locked]
    public ?string $seriesStart = null;

    public string $editScope = 'series';

    #[Locked]
    public ?int $savedTransactionId = null;

    #[Locked]
    public ?string $savedDate = null;

    /** @var array<string, mixed> Ledger state before the save reset pagination. */
    #[Locked]
    public array $previousView = [];

    /** @var array{?int, string}|null Only needed for the render after "View saved entry". */
    private ?array $entryToReveal = null;

    #[Url(as: 'new', except: false)]
    public bool $new = false;

    public string $status = '';

    public string $type = Transaction::TYPE_EXPENSE;

    public string $amount = '';

    public string $date;

    public ?string $description = null;

    public ?int $category_id = null;

    public bool $is_recurring = false;

    public ?string $frequency = null;

    public ?string $recurring_until = null;

    public bool $hasEndDate = false;

    public ?int $transactionId = null;

    public ?int $deletingTransactionId = null;

    public ?string $deletingOccurrenceDate = null;

    public string $deletingDescription = '';

    public bool $deletingIsRecurring = false;

    #[Url(as: 'category')]
    public ?int $filterParentCategory = null;

    #[Url(as: 'subcategory')]
    public ?int $filterSubCategory = null;

    #[Url(as: 'type')]
    public ?string $filterType = null;

    #[Url(as: 'import')]
    public ?int $filterImportId = null;

    public function mount(): void
    {
        $this->date = $this->defaultTransactionDate();
        $this->normaliseFilterType();
        if ($this->filterImportId && !BankStatementImport::forUser((int) Auth::id())->whereKey($this->filterImportId)->exists()) {
            $this->filterImportId = null;
        }

        if ($this->filterImportId) {
            $this->scope = 'all';
        }

        if ($this->scope === 'all' && !request()->has('within')) {
            $this->searchScope = 'history';
        }

        if ($this->searchScope === 'month') {
            $this->scope = 'month';
        }

        if ($this->new) {
            $this->openModal();
        }
    }

    public function render(): View
    {
        $userId = (int) Auth::id();

        // Form categories: only those matching the currently selected type, grouped by parent.
        $formCategories = Category::forUser($userId)
            ->where('type', $this->type)
            ->parents()
            ->with('children')
            ->orderBy('name')
            ->get();

        // Filter categories: all parent categories with children eager-loaded (type-independent).
        $filterCategories = Category::forUser($userId)
            ->parents()
            ->with('children')
            ->orderBy('name')
            ->get();

        // Subcategories for the drill-down dropdown (children of the selected parent).
        $filterSubCategories = collect();
        if ($this->filterParentCategory) {
            $parentCategory = $filterCategories->firstWhere('id', $this->filterParentCategory);
            $filterSubCategories = $parentCategory->children ?? collect();
        }

        // Resolve effective filter: subcategory takes precedence; parent expands to include all children.
        $effectiveCategoryFilter = null;
        if ($this->filterSubCategory) {
            $effectiveCategoryFilter = $this->filterSubCategory;
        } elseif ($this->filterParentCategory) {
            $selected = $filterCategories->firstWhere('id', $this->filterParentCategory);
            $effectiveCategoryFilter = $selected
                ? $selected->children->pluck('id')->push($selected->id)->all()
                : $this->filterParentCategory;
        }

        $search = trim($this->search);
        $searching = $search !== '';
        $showingRecorded = !$searching && $this->scope === 'all';
        $monthSearch = $searching && $this->searchScope === 'month';

        if ($searching || $showingRecorded) {
            $pattern = '%' . $search . '%';
            $amount = $this->searchAmount($search);
            $direction = match (true) {
                str_starts_with($search, '+') => Transaction::TYPE_INCOME,
                str_starts_with($search, '-'), str_starts_with($search, '−') => Transaction::TYPE_EXPENSE,
                default => null,
            };
            $start = $monthSearch ? $this->selectedPeriod()->startOfMonth() : null;
            $through = $start?->endOfMonth() ?? today()->endOfDay();

            $query = Transaction::forUser($userId)
                ->forCategory($effectiveCategoryFilter)
                ->with('category.parent')
                ->when($this->filterImportId, fn (Builder $builder) => $builder->where('source_import_id', $this->filterImportId))
                ->when($this->filterType, fn (Builder $builder): Builder => $this->applyTypeFilter($builder))
                ->when($searching, function (Builder $query) use ($pattern, $amount, $through, $start, $direction): void {
                    $query->whereDate('date', '<=', $through)->with('occurrenceExceptions');
                    if ($start instanceof CarbonImmutable) {
                        $query->where(fn (Builder $candidate) => $candidate->where('is_recurring', true)
                            ->orWhereDate('date', '>=', $start));
                    }
                    if ($direction && $amount !== null) {
                        $query->where('type', $direction)->where('amount', $amount);
                    } else {
                        $query->where(function (Builder $builder) use ($pattern, $amount): void {
                            $builder->where('description', 'like', $pattern)
                                ->orWhereHas('category', function (Builder $builder) use ($pattern): void {
                                    $builder->where('name', 'like', $pattern)
                                        ->orWhereHas('parent', fn (Builder $builder) => $builder->where('name', 'like', $pattern));
                                });

                            if ($amount !== null) {
                                $builder->orWhere('amount', $amount);
                            }
                        });
                    }
                })
                ->orderByDesc('date')
                ->orderByDesc('id');

            if ($searching) {
                $occurrences = $query->get()->flatMap(
                    fn (Transaction $transaction): Collection => $transaction->projectOccurrencesForRange($start ?? $transaction->date, $through),
                )->sortBy([['date', 'desc'], ['id', 'desc']])->values();
                $page = $this->getPage();
                $transactions = new LengthAwarePaginator(
                    $occurrences->forPage($page, 20)->values(),
                    $occurrences->count(),
                    20,
                    $page,
                    ['path' => LengthAwarePaginator::resolveCurrentPath()],
                );
            } else {
                $transactions = $query->paginate(20);
            }
        } else {
            $transactions = TransactionReport::projectedForMonth($userId, $this->periodMonth, $this->periodYear, $effectiveCategoryFilter)
                ->when($this->filterImportId, fn ($items) => $items->where('source_import_id', $this->filterImportId))
                ->when($this->filterType, fn ($items) => $items->filter(fn (Transaction $transaction): bool => $this->matchesTypeFilter($transaction)))
                ->sortByDesc('date');
        }

        $subtotals = null;
        if ($transactions instanceof Collection && $transactions->isNotEmpty() && ($effectiveCategoryFilter || $this->filterType)) {
            $subtotals = [
                'actual' => MonthlyFlow::ledgerTotals($transactions->where('date', '<=', today()->endOfDay())),
                'projected' => MonthlyFlow::ledgerTotals($transactions),
            ];
        }

        return view('livewire.transactions.manager', [
            'entryToReveal' => $this->entryToReveal,
            'subtotals' => $subtotals,
            'period' => $this->selectedPeriod(),
            'transactions' => $transactions,
            'searching' => $searching,
            'monthSearch' => $monthSearch,
            'showingRecorded' => $showingRecorded,
            'showingAllDates' => $searching || $showingRecorded,
            'formCategories' => $formCategories,
            'filterCategories' => $filterCategories,
            'filterSubCategories' => $filterSubCategories,
            'periodLabel' => $this->selectedPeriod()->label(),
        ]);
    }

    public function save(): void
    {
        $this->clearFeedback();
        if ($this->seriesStart) {
            if (!in_array($this->editScope, $this->occurrenceDate ? ['only', 'future', 'series'] : ['series'], true)) {
                $this->addError('save', 'Choose which occurrences to change.');

                return;
            }
            // A series stays recurring unless we are replacing just one occurrence.
            $this->is_recurring = $this->editScope !== 'only';
        }
        $data = $this->validate($this->rules());
        $data['user_id'] = Auth::id();

        if (!$data['is_recurring']) {
            $data['frequency'] = null;
            $data['recurring_until'] = null;
        }

        $saved = TransactionEditor::save($this->transactionId, $this->occurrenceDate, $this->editScope, $data);
        if (!$saved instanceof Transaction) {
            $this->addError('save', 'Transaction not found. Refresh the ledger and try again.');

            return;
        }

        $previousView = $this->ledgerView();
        $this->resetForm();
        $this->resetPage();
        $this->previousView = $previousView;
        $this->savedTransactionId = $saved->id;
        $this->savedDate = $saved->date->toDateString();
        $this->status = 'Transaction saved successfully.';
        $this->dispatch('close-transaction-modal');
    }

    public function viewSavedEntry(): void
    {
        if (!$this->savedDate) {
            return;
        }

        $previousView = $this->previousView;
        $date = CarbonImmutable::parse($this->savedDate);
        $this->entryToReveal = [$this->savedTransactionId, $this->savedDate];
        $this->clearFilters();
        $this->updateSelectedPeriod($date->month, $date->year);
        if ($previousView !== $this->ledgerView()) {
            $this->previousView = $previousView;
        }

        $this->dispatch('reveal-saved-entry');
        $this->syncPeriod();
    }

    public function returnToResults(): void
    {
        if (!$this->previousView) {
            return;
        }

        $this->fill($this->previousView);
        $this->clearFeedback();
        $this->syncPeriod();
        $this->dispatch('ledger-results-restored');
    }

    /** @return array<string, mixed> */
    private function ledgerView(): array
    {
        return $this->only([
            'periodMonth', 'periodYear', 'search', 'searchScope', 'scope',
            'filterParentCategory', 'filterSubCategory', 'filterType', 'filterImportId',
        ]) + ['paginators.page' => $this->getPage()];
    }

    private function syncPeriod(): void
    {
        $user = Auth::user() ?? abort(401);
        $period = $this->selectedPeriod();
        $user->setSelectedPeriod($period->month, $period->year);
        $this->dispatch('period-changed', month: $period->month, year: $period->year)->to(PeriodSelector::class);
    }

    public function openModal(): void
    {
        $this->clearFeedback();
        $this->resetForm();
        $this->type = $this->filterType ?? Transaction::TYPE_EXPENSE;
        $categoryId = $this->filterSubCategory ?: $this->filterParentCategory;
        if ($categoryId > 0) {
            $category = Category::forUser((int) Auth::id())->find($categoryId);
            if ($category && (!$this->filterType || $category->type === $this->filterType)) {
                $this->type = $category->type;
                $this->category_id = $category->id;
            }
        }
        $this->dispatch('open-transaction-modal');
    }

    /** @return list<array{id: int, name: string, suggested: bool}> */
    #[Renderless]
    public function categoryShortcuts(string $type, string $description): array
    {
        $userId = Auth::id();

        return Transaction::query()
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->where('transactions.user_id', $userId)
            ->where('categories.user_id', $userId)
            ->where('transactions.type', $type)
            ->where('categories.type', $type)
            ->select(['categories.id', 'categories.name'])
            ->selectRaw("COUNT(CASE WHEN LOWER(TRIM(transactions.description)) = LOWER(NULLIF(?, '')) THEN 1 END) AS hits", [trim($description)])
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('hits')
            ->orderByRaw('COUNT(*) DESC, MAX(transactions.id) DESC')
            ->limit(3)
            ->toBase()->get()
            ->map(static fn ($row): array => ['id' => $row->id, 'name' => $row->name, 'suggested' => $row->hits > 0])
            ->all()
            |> array_values(...);
    }

    public function edit(int $transactionId, ?string $occurrenceDate = null): void
    {
        $transaction = Transaction::forUser((int) Auth::id())->findOrFail($transactionId);

        $this->clearFeedback();
        $this->resetForm();
        $this->transactionId = $transaction->id;
        $this->type = $transaction->type;
        $this->amount = (string) $transaction->amount;
        $this->description = $transaction->description;
        $this->category_id = $transaction->category_id;
        if ($occurrenceDate !== null && !Carbon::hasFormat($occurrenceDate, 'Y-m-d')) {
            $this->addError('save', 'Invalid occurrence date.');

            return;
        }

        $this->seriesStart = $transaction->is_recurring ? $transaction->date->toDateString() : null;
        $this->occurrenceDate = $transaction->is_recurring ? $occurrenceDate : null;
        $this->editScope = $this->occurrenceDate ? 'only' : 'series';
        $this->loadSchedule($transaction);

        $this->dispatch('open-transaction-modal');
    }

    public function updatedEditScope(): void
    {
        if ($this->occurrenceDate && $this->transactionId) {
            $this->loadSchedule(Transaction::forUser((int) Auth::id())->findOrFail($this->transactionId));
            $this->resetValidation();
        }
    }

    private function loadSchedule(Transaction $transaction): void
    {
        $this->date = $this->editScope === 'series' ? $transaction->date->toDateString() : ($this->occurrenceDate ?? $transaction->date->toDateString());
        $this->is_recurring = $transaction->is_recurring && $this->editScope !== 'only';
        $this->frequency = $this->is_recurring ? $transaction->frequency : null;
        $this->recurring_until = $this->is_recurring ? $transaction->recurring_until?->toDateString() : null;
        $this->hasEndDate = $this->recurring_until !== null;
    }

    public function confirmDelete(int $transactionId, ?string $occurrenceDate = null): void
    {
        $transaction = Transaction::forUser((int) Auth::id())->findOrFail($transactionId);

        $this->clearFeedback();
        $this->deletingTransactionId = $transaction->id;
        $this->deletingOccurrenceDate = $occurrenceDate;
        $this->deletingDescription = $transaction->description ?: 'this transaction';
        $this->deletingIsRecurring = $transaction->is_recurring;
        $this->dispatch('open-delete-transaction-modal');
    }

    public function delete(bool $entireSeries = false): void
    {
        if (!$this->deletingTransactionId) {
            return;
        }

        $transaction = Transaction::forUser((int) Auth::id())->findOrFail($this->deletingTransactionId);

        if ($transaction->is_recurring) {
            if ($entireSeries) {
                $transaction->delete();
                $this->finishDelete('Recurring transaction series removed.');

                return;
            }

            if ($this->deletingOccurrenceDate === null) {
                $this->addError('delete', 'An occurrence date is required.');

                return;
            }

            try {
                $parsedDate = Carbon::createFromFormat('Y-m-d', $this->deletingOccurrenceDate, config('app.timezone'));
                assert($parsedDate instanceof Carbon);
            } catch (InvalidFormatException) {
                $this->addError('delete', 'Invalid occurrence date.');

                return;
            }

            $transaction->occurrenceExceptions()->firstOrCreate(['date' => $parsedDate->toDateString()]);
            $this->finishDelete('Transaction occurrence removed.');

            return;
        }

        $transaction->delete();
        $this->finishDelete('Transaction removed.');
    }

    private function finishDelete(string $message): void
    {
        $this->deletingTransactionId = null;
        $this->deletingOccurrenceDate = null;
        $this->deletingDescription = '';
        $this->deletingIsRecurring = false;
        $this->resetPage();
        $this->status = $message;
        $this->dispatch('close-delete-transaction-modal');
    }

    // Search, filters and period changes all reset the page, even on page one.
    public function updatedPaginators(): void
    {
        $this->clearFeedback();
    }

    private function clearFeedback(): void
    {
        $this->reset('status', 'savedTransactionId', 'savedDate', 'previousView');
    }

    /** Clear the selected category when the transaction type changes. */
    public function updatedType(): void
    {
        $this->category_id = null;
    }

    /** Reset the subcategory drill-down whenever the parent category changes. */
    public function updatedFilterParentCategory(): void
    {
        $this->filterSubCategory = null;
        $this->resetPage();
    }

    public function updatedFilterSubCategory(): void
    {
        $this->resetPage();
    }

    public function updatedFilterType(): void
    {
        $this->normaliseFilterType();
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedScope(): void
    {
        $this->searchScope = $this->scope === 'all' ? 'history' : 'month';
        $this->resetPage();
    }

    public function updatedSearchScope(): void
    {
        if ($this->searchScope === 'month') {
            $this->scope = 'month';
        }

        $this->resetPage();
    }

    #[On('period-changed')]
    public function updateSelectedPeriod(int $month, int $year): void
    {
        $this->applyPeriod(SelectedPeriod::clamp($month, $year));
        $this->scope = 'month';
        $this->searchScope = 'month';
        $this->resetPage();
    }

    public function clearSearch(): void
    {
        $this->search = '';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->searchScope = 'month';
        $this->scope = 'month';
        $this->filterParentCategory = null;
        $this->filterSubCategory = null;
        $this->filterType = null;
        $this->filterImportId = null;
        $this->resetPage();
    }

    public function showSelectedMonth(): void
    {
        $this->scope = 'month';
        $this->searchScope = 'month';
        $this->resetPage();
    }

    public function updatedIsRecurring(bool $value): void
    {
        if ($this->seriesStart) {
            // Existing series are ended explicitly. Never silently convert history into a one-off.
            $this->is_recurring = $this->editScope !== 'only';

            return;
        }
        if (!$value) {
            $this->frequency = null;
            $this->recurring_until = null;
            $this->hasEndDate = false;

            return;
        }

        if (!$this->frequency) {
            $this->frequency = 'monthly';
        }
    }

    public function updatedHasEndDate(bool $value): void
    {
        if (!$value) {
            $this->recurring_until = null;
            $this->resetValidation('recurring_until');
        }
    }

    public function resetForm(): void
    {
        $this->new = false;
        $this->transactionId = null;
        $this->occurrenceDate = null;
        $this->seriesStart = null;
        $this->editScope = 'series';
        $this->type = Transaction::TYPE_EXPENSE;
        $this->amount = '';
        $this->date = $this->defaultTransactionDate();
        $this->description = null;
        $this->category_id = null;
        $this->is_recurring = false;
        $this->frequency = null;
        $this->recurring_until = null;
        $this->hasEndDate = false;

        $this->resetValidation();
        $this->resetErrorBag();
    }

    /** @return list<string> */
    public function recurringPreview(): array
    {
        if (!$this->is_recurring || trim($this->date) === '' || !in_array($this->frequency, ['weekly', 'monthly', 'quarterly', 'yearly'], true)) {
            return [];
        }

        try {
            $start = Carbon::parse($this->date)->startOfDay();
            $end = match ($this->frequency) {
                'weekly' => $start->copy()->addWeeks(2),
                'monthly' => $start->copy()->addMonths(2)->endOfMonth(),
                'quarterly' => $start->copy()->startOfMonth()->addQuarters(2)->endOfMonth(),
                default => $start->copy()->addYears(2)->endOfYear(),
            };
            $anchorDay = null;
            if ($this->seriesStart && $this->date === ($this->editScope === 'future' ? $this->occurrenceDate : $this->seriesStart)) {
                $series = Transaction::forUser((int) Auth::id())->find($this->transactionId);
                if ($series && $series->frequency === $this->frequency) {
                    $anchorDay = $series->recurrence_day ?? $series->date->day;
                }
            }

            $transaction = new Transaction([
                'recurrence_day' => $anchorDay,
                'date' => $start,
                'is_recurring' => true,
                'frequency' => $this->frequency,
                'recurring_until' => $this->recurring_until,
            ]);

            /** @var list<string> $preview */
            $preview = $transaction->projectOccurrencesForRange($start, $end)
                ->map(fn (Transaction $transaction): string => $transaction->date->format('j M Y'))
                ->all();

            return $preview;
        } catch (InvalidFormatException) {
            return [];
        }
    }

    /**
     * Default a new transaction's date to today when viewing the current month,
     * otherwise to the first day of the selected period.
     */
    private function defaultTransactionDate(): string
    {
        $selectedPeriod = $this->selectedPeriod();

        return $selectedPeriod->isCurrentMonth() || $this->scope === 'all' || (trim($this->search) !== '' && $this->searchScope === 'history')
            ? now()->toDateString()
            : $selectedPeriod->startOfMonth()->toDateString();
    }

    private function normaliseFilterType(): void
    {
        if (
            $this->filterType !== null
            && !in_array($this->filterType, [Transaction::TYPE_INCOME, Transaction::TYPE_EXPENSE], true)
        ) {
            $this->filterType = null;
        }
    }

    /** @param Builder<Transaction> $builder
     *  @return Builder<Transaction>
     */
    private function applyTypeFilter(Builder $builder): Builder
    {
        return $builder->where('type', $this->filterType);
    }

    private function matchesTypeFilter(Transaction $transaction): bool
    {
        return $transaction->type === $this->filterType;
    }

    private function searchAmount(string $search): ?string
    {
        if (!preg_match('/^[+−-]?\s*£?\s*(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?$/u', $search)) {
            return null;
        }

        $normalized = preg_replace('/[,+−£\s-]/u', '', $search);
        if (!$normalized || strlen(explode('.', $normalized)[0]) > 10) {
            return null;
        }

        return Money::fromPennies(Money::normalize($normalized));
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(): array
    {
        return [
            'type' => ['required', 'in:income,expense'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31',
                ...($this->editScope === 'future' && $this->occurrenceDate ? ['after_or_equal:' . $this->occurrenceDate] : [])],
            'description' => ['nullable', 'string', 'max:500'],
            'category_id' => [
                'nullable',
                Rule::exists('categories', 'id')
                    ->where('user_id', Auth::id())
                    ->where('type', $this->type),
            ],
            'is_recurring' => ['boolean'],
            'frequency' => ['nullable', 'required_if:is_recurring,true', 'in:weekly,monthly,quarterly,yearly'],
            'recurring_until' => ['nullable', Rule::requiredIf($this->is_recurring && $this->hasEndDate), 'date', 'after_or_equal:date'],
        ];
    }
}
