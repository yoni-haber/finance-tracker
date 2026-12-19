<?php

declare(strict_types=1);

namespace App\Livewire\Statements;

use App\Models\BankStatementImport;
use App\Models\Category;
use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Support\BankStatement\CategorySuggestions;
use App\Support\BankStatement\DuplicateDetector;
use App\Support\Money;
use App\Support\StatementImportCommitter;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
#[Title('Review Import')]
class StatementImportReview extends Component
{
    use WithPagination;

    private const int PAGE_SIZE = 25;

    public BankStatementImport $import;

    public ?int $editingTransactionId = null;

    public ?int $deletingTransactionId = null;

    /** @var array<int, int> */
    public array $selectedTransactionIds = [];

    /** @var array<int, array{token:string, skip:bool}> */
    #[Locked]
    public array $ledgerDecisions = [];

    #[Locked]
    public string $reviewedRows;

    public string $viewFilter = 'all';

    /**
     * @var array{
     *     description?: string,
     *     amount?: string,
     *     date?: string,
     *     type?: string,
     *     category_id?: int|null
     * }
     */
    public array $editForm = [];

    public function updatedEditFormType(): void
    {
        $this->editForm['category_id'] = null;
    }

    public function updatedViewFilter(): void
    {
        $this->resetPage();
        $this->selectedTransactionIds = [];
        $this->resetValidation('bulk_assign');
    }

    /**
     * @param array<int, int> $transactionIds
     */
    public function toggleVisibleSelection(array $transactionIds): void
    {
        $selectableIds = $this->import->importedTransactions()
            ->where('is_duplicate', false)->pluck('id')->all();
        $visibleIds = array_intersect($selectableIds, $transactionIds);
        $selectedIds = array_intersect($selectableIds, array_map(intval(...), $this->selectedTransactionIds));

        $this->selectedTransactionIds = array_diff($visibleIds, $selectedIds) === []
            ? array_values(array_diff($selectedIds, $visibleIds))
            : array_values(array_unique([...$selectedIds, ...$visibleIds]));
        $this->resetValidation('bulk_assign');
    }

    private function deselectTransaction(int $transactionId): void
    {
        $this->selectedTransactionIds = array_values(array_filter(
            $this->selectedTransactionIds,
            fn (int $selectedId): bool => $selectedId !== $transactionId,
        ));
    }

    public function mount(int $importId): void
    {
        try {
            $this->import = BankStatementImport::with(['bankProfile'])
                ->forUser((int) Auth::id())
                ->findOrFail($importId);
        } catch (ModelNotFoundException) {
            $this->redirectRoute('statements.import');

            return;
        }

        if (!$this->import->isParsed()) {
            session()->flash('error', 'Import is not ready for review.');
            $this->redirectRoute('statements.import', navigate: true);

            return;
        }

        new DuplicateDetector($this->import->user_id)->restoreMissingMatches($this->import);
    }

    public function render(): View
    {
        $transactions = $this->import->importedTransactions()
            ->orderBy('date', 'desc')
            ->orderBy('created_at')->orderBy('id')
            ->get();

        $this->reviewedRows = StatementImportCommitter::reviewKey($transactions->where('is_duplicate', false));
        $matches = new DuplicateDetector($this->import->user_id)->ledgerMatches($transactions);
        $this->ledgerDecisions = array_intersect_key($this->ledgerDecisions, $matches);
        $unresolved = 0;
        foreach ($transactions as $row) {
            if (!isset($matches[$row->id])) {
                continue;
            }

            $decision = $this->ledgerDecisions[$row->id] ?? null;
            if (($decision['token'] ?? null) !== $matches[$row->id]['token']) {
                unset($this->ledgerDecisions[$row->id]);
                $unresolved++;
            } elseif ($decision['skip']) {
                // Preview the choice. Only commit writes it to the staged row.
                $row->is_duplicate = true;
            }
        }
        $summary = [
            'total' => $transactions->count(),
            'duplicates' => $transactions->where('is_duplicate', true)->count(),
            'new_transactions' => $transactions->where('is_duplicate', false)->count(),
            'total_amount' => Money::fromPennies($transactions->where('is_duplicate', false)->sum(static fn (ImportedTransaction $row): int => Money::normalize($row->amount))),
        ];
        $needsCategory = fn (ImportedTransaction $importedTransaction): bool => !$importedTransaction->is_duplicate && $importedTransaction->category_id === null;
        $summary['needs_attention'] = $transactions->filter($needsCategory)->count();

        $possibleDuplicateIds = $transactions->where('is_duplicate', false)
            ->groupBy('hash')
            ->filter(fn ($rows): bool => $rows->count() > 1)
            ->flatMap(fn ($rows) => $rows->pluck('id'))
            ->all();
        $possibleDuplicateIds = array_unique([...$possibleDuplicateIds, ...array_keys($matches)]);
        $possibleIds = array_fill_keys($possibleDuplicateIds, true);
        $summary['possible_duplicates'] = count($possibleDuplicateIds);
        $summary['included_matches'] = $transactions->filter(static fn (ImportedTransaction $row): bool => isset($possibleIds[$row->id]) && !$row->is_duplicate)->count();

        $visibleTransactions = $transactions->filter(fn (ImportedTransaction $importedTransaction): bool => match ($this->viewFilter) {
            'needs_attention' => $needsCategory($importedTransaction),
            'ready' => !$importedTransaction->is_duplicate && !$needsCategory($importedTransaction),
            'possible' => isset($possibleIds[$importedTransaction->id]),
            'duplicates' => $importedTransaction->is_duplicate,
            default => true,
        })->values();

        $selectedIds = array_map(intval(...), $this->selectedTransactionIds);
        $bulkSelectionType = null;
        if ($selectedIds !== []) {
            $selectedTxs = $transactions->whereIn('id', $selectedIds)->where('is_duplicate', false);
            $types = $selectedTxs->map(fn (ImportedTransaction $importedTransaction): string => $this->determineTransactionType($importedTransaction))->unique();
            if ($types->count() === 1) {
                $bulkSelectionType = $types->first();
            }
        }

        $page = min($this->getPage(), (int) ceil($visibleTransactions->count() / self::PAGE_SIZE));
        if ($page !== $this->getPage()) {
            // Livewire normalises an empty result (page zero) to the first page.
            $this->setPage($page);
        }
        $page = $this->getPage();
        $rows = $visibleTransactions->forPage($page, self::PAGE_SIZE)->values();
        $pagination = new LengthAwarePaginator($rows, $visibleTransactions->count(), self::PAGE_SIZE, $page);

        return view('livewire.statements.import-review', [
            'transactions' => $rows,
            'pagination' => $pagination,
            'ledgerMatches' => $matches,
            'unresolved' => $unresolved,
            'summary' => $summary,
            'possibleDuplicateIds' => $possibleDuplicateIds,
            'categorySuggestions' => CategorySuggestions::forRows($this->import, $rows),
            'bulkSelectionType' => $bulkSelectionType,
            'categories' => Category::forUser((int) Auth::id())
                ->parents()
                ->with('children')
                ->orderBy('name')
                ->get(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'editForm.description' => 'required|string|max:500',
            'editForm.amount' => 'required|numeric|decimal:0,2|min:0.01|max:9999999999.99',
            'editForm.date' => 'required|date_format:Y-m-d',
            'editForm.type' => 'required|in:income,expense',
            'editForm.category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', Auth::id()),
                function ($attribute, $value, $fail): void {
                    if ($value) {
                        /** @var Category|null $category */
                        $category = Category::find($value);
                        if ($category && $category->type !== ($this->editForm['type'] ?? null)) {
                            $fail(sprintf('This category is for %s transactions.', $category->type));
                        }
                    }
                },
            ],
        ];
    }

    public function editTransaction(int $transactionId): void
    {
        /** @var ImportedTransaction $importedTransaction */
        $importedTransaction = $this->import->importedTransactions()->findOrFail($transactionId);

        $this->editingTransactionId = $transactionId;
        $this->editForm = [
            'description' => $importedTransaction->description,
            'amount' => Money::fromPennies(abs(Money::normalize($importedTransaction->amount))),
            'date' => $importedTransaction->date->toDateString(),
            'type' => $this->determineTransactionType($importedTransaction),
            'category_id' => $importedTransaction->category_id,
        ];
    }

    public function updateTransaction(): void
    {
        $this->editForm['description'] = Str::squish(Str::upper($this->editForm['description'] ?? ''));
        $form = $this->validate()['editForm'];

        /** @var ImportedTransaction $importedTransaction */
        $importedTransaction = $this->import->importedTransactions()->findOrFail($this->editingTransactionId);

        $normalizedDescription = $form['description'];
        $pennies = Money::normalize($form['amount']);
        $amount = Money::fromPennies($form['type'] === Transaction::TYPE_EXPENSE ? -$pennies : $pennies);

        $identityChanged = $normalizedDescription !== Str::squish(Str::upper($importedTransaction->description))
            || $amount !== $importedTransaction->amount
            || $form['date'] !== $importedTransaction->date->toDateString();
        if ($identityChanged) {
            unset($this->ledgerDecisions[$importedTransaction->id]);
        }

        $duplicateDetector = new DuplicateDetector($this->import->user_id);
        $hash = $duplicateDetector->generateTransactionHash(
            $this->import->user_id,
            $form['date'],
            $amount,
            $normalizedDescription,
        );
        $isDuplicate = $identityChanged
            ? $duplicateDetector->isDuplicateExcluding($hash, $importedTransaction->id)
            : $importedTransaction->is_duplicate;
        $importedTransaction->update([
            'description' => $normalizedDescription,
            'amount' => $amount,
            'date' => $form['date'],
            'category_id' => ($form['category_id'] ?? null) ?: null,
            'provisional_duplicate' => $identityChanged ? $isDuplicate : $importedTransaction->provisional_duplicate,
            'hash' => $hash,
            'is_duplicate' => $isDuplicate,
        ]);

        if ($isDuplicate) {
            $this->deselectTransaction($importedTransaction->id);
        }

        $this->cancelEdit();
        session()->flash('status', 'Transaction updated successfully.');
    }

    /**
     * @throws ValidationException
     */
    public function updateCategory(int $transactionId, int|string|null $categoryId): void
    {
        $categoryId = $categoryId === '' ? null : $categoryId;

        if ($categoryId !== null) {
            $category = Category::where('id', $categoryId)->where('user_id', Auth::id())->first();

            if (!$category) {
                throw ValidationException::withMessages([
                    'categoryId' => 'The selected category is invalid.',
                ]);
            }

            /** @var ImportedTransaction $transaction */
            $transaction = $this->import->importedTransactions()->findOrFail($transactionId);
            $transactionType = $this->determineTransactionType($transaction);

            if ($category->type !== $transactionType) {
                throw ValidationException::withMessages([
                    'categoryId' => sprintf('This category is for %s transactions, but this is a %s transaction.', $category->type, $transactionType),
                ]);
            }

            $transaction->update(['category_id' => $categoryId]);

            return;
        }

        /** @var ImportedTransaction $transaction */
        $transaction = $this->import->importedTransactions()->findOrFail($transactionId);
        $transaction->update(['category_id' => null]);
    }

    public function updateType(int $transactionId, string $type): void
    {
        /** @var ImportedTransaction $importedTransaction */
        $importedTransaction = $this->import->importedTransactions()->findOrFail($transactionId);

        $pennies = abs(Money::normalize($importedTransaction->amount));
        $amount = Money::fromPennies($type === Transaction::TYPE_EXPENSE ? -$pennies : $pennies);

        if ($amount === $importedTransaction->amount) {
            return;
        }

        unset($this->ledgerDecisions[$transactionId]);
        $duplicateDetector = new DuplicateDetector($this->import->user_id);
        $hash = $duplicateDetector->generateTransactionHash(
            $this->import->user_id,
            $importedTransaction->date,
            $amount,
            $importedTransaction->description,
        );
        $isDuplicate = $duplicateDetector->isDuplicateExcluding($hash, $importedTransaction->id);
        $importedTransaction->update([
            'amount' => $amount,
            'category_id' => null,
            'provisional_duplicate' => $isDuplicate,
            'hash' => $hash,
            'is_duplicate' => $isDuplicate,
        ]);

        if ($isDuplicate) {
            $this->deselectTransaction($transactionId);
        }
    }

    public function confirmDeleteTransaction(int $transactionId): void
    {
        $this->deletingTransactionId = $transactionId;
        $this->dispatch('open-delete-modal');
    }

    public function deleteTransaction(): void
    {
        if ($this->deletingTransactionId) {
            $this->import->importedTransactions()->findOrFail($this->deletingTransactionId)->delete();
            $this->deselectTransaction($this->deletingTransactionId);
            $this->deletingTransactionId = null;
            session()->flash('status', 'Transaction removed from import.');
        }

        $this->dispatch('close-delete-modal');
    }

    private function determineTransactionType(ImportedTransaction $importedTransaction): string
    {
        return Money::normalize($importedTransaction->amount) < 0 ? Transaction::TYPE_EXPENSE : Transaction::TYPE_INCOME;
    }

    public function reviewMatches(): void
    {
        $this->viewFilter = 'possible';
        $this->updatedViewFilter();
        $this->dispatch('review-matches');
    }

    public function resolveMatch(int $id, bool $skip): void
    {
        $rows = $this->import->importedTransactions()->whereKey($id)->committable()->get();
        $match = new DuplicateDetector($this->import->user_id)->ledgerMatches($rows)[$id] ?? null;
        if (!$match) {
            return;
        }

        $this->ledgerDecisions[$id] = ['token' => $match['token'], 'skip' => $skip];
        if ($skip) {
            $this->deselectTransaction($id);
        }
        $this->resetValidation('commit');
    }

    public function commitImport(): void
    {
        if (!$this->import->isParsed()) {
            $this->addError('commit', 'Import is not ready to be committed.');

            return;
        }

        $committer = new StatementImportCommitter($this->import);
        if (!$committer->commit($this->ledgerDecisions, $this->reviewedRows)) {
            $this->addError('commit', 'Could not import. Review any outstanding matches and try again.');

            return;
        }

        session()->flash('status', 'Transactions imported successfully.');
        $this->redirectRoute('statements.import');
    }

    public function backToImport(): void
    {
        $this->redirectRoute('statements.import');
    }

    public function cancelEdit(): void
    {
        $this->editingTransactionId = null;
        $this->editForm = [];
        $this->resetValidation();
    }

    /**
     * Assign a category to all currently selected transactions.
     * All selected transactions must share the same type, and the category type must match.
     */
    public function bulkAssignCategory(int $categoryId): void
    {
        $category = Category::where('id', $categoryId)->where('user_id', Auth::id())->first();

        if (!$category) {
            $this->addError('bulk_assign', 'The selected category is invalid.');

            return;
        }

        $selectedIds = array_map(intval(...), $this->selectedTransactionIds);

        if ($selectedIds === []) {
            return;
        }

        $transactions = $this->import->importedTransactions()
            ->whereIn('id', $selectedIds)
            ->where('is_duplicate', false)
            ->get();

        $types = $transactions->map(fn (ImportedTransaction $importedTransaction): string => $this->determineTransactionType($importedTransaction))->unique();

        if ($types->count() > 1) {
            $this->addError('bulk_assign', 'Selected transactions have mixed types (income and expense). Choose transactions of the same type before assigning a category.');

            return;
        }

        $transactionType = $types->first();

        if ($category->type !== $transactionType) {
            $this->addError('bulk_assign', sprintf(
                'This category is for %s transactions, but the selected transactions are %s.',
                $category->type,
                $transactionType,
            ));

            return;
        }

        $this->import->importedTransactions()
            ->whereIn('id', $selectedIds)
            ->where('is_duplicate', false)
            ->update(['category_id' => $categoryId]);

        $this->selectedTransactionIds = [];
        session()->flash('status', sprintf('Category assigned to %d transaction%s.', $transactions->count(), $transactions->count() !== 1 ? 's' : ''));
    }

    public function confirmBulkDelete(): void
    {
        $this->dispatch('open-bulk-delete-modal');
    }

    public function bulkDeleteTransactions(): void
    {
        $selectedIds = array_map(intval(...), $this->selectedTransactionIds);

        $deleted = 0;
        if ($selectedIds !== []) {
            $deleted = $this->import->importedTransactions()
                ->whereIn('id', $selectedIds)
                ->where('is_duplicate', false)
                ->delete();
        }

        $this->selectedTransactionIds = [];
        $this->dispatch('close-bulk-delete-modal');

        if ($deleted > 0) {
            session()->flash('status', sprintf('%d transaction%s removed from import.', $deleted, $deleted !== 1 ? 's' : ''));
        }
    }
}
