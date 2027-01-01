<?php

declare(strict_types=1);

namespace App\Livewire\NetWorth;

use App\Models\NetWorthEntry;
use App\Support\Money;
use App\Support\NetWorthSummary;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * @property-read int $calculatedNetWorthValue
 * @property-read string $calculatedNetWorth
 * @property-read string $calculatedNetWorthStyle
 * @property-read string $assetTotalFormatted
 * @property-read string $liabilityTotalFormatted
 */
#[Layout('components.layouts.app')]
#[Title('Net Worth')]
class NetWorthTracker extends Component
{
    use WithPagination;

    private const string AMOUNT_RULES = 'required|numeric|min:0|max:9999999999999.99|decimal:0,2';

    public string $date;

    public bool $ledgerConfirmed = false;

    /**
     * @var array<mixed, array<string, string>>
     */
    public array $assetLines = [];

    /**
     * @var array<mixed, array<string, string>>
     */
    public array $liabilityLines = [];

    public string $newAssetCategory = '';

    public string $newAssetAmount = '';

    public string $newLiabilityCategory = '';

    public string $newLiabilityAmount = '';

    public ?int $editingAssetIndex = null;

    public ?int $editingLiabilityIndex = null;

    public ?int $conflictingEntryId = null;

    public ?int $entryId = null;

    public ?string $copiedFromDate = null;

    public ?int $deletingEntryId = null;

    public string $deletingEntryDate = '';

    public function mount(): void
    {
        $this->date = now()->toDateString();
    }

    public function render(): View
    {
        $summary = NetWorthSummary::forUser((int) Auth::id());

        $entries = NetWorthEntry::where('user_id', Auth::id())
            ->with('lineItems')
            ->orderByDesc('date')
            ->paginate(25);

        return view('livewire.net-worth.tracker', [
            'entries' => $entries,
            'latestEntry' => $summary['latest'],
            'snapshotChange' => $summary['change'],
        ]);
    }

    public function save(): void
    {
        $this->conflictingEntryId = null;
        // A completed inline row belongs to this save, even if Add was not clicked.
        if ($this->newAssetCategory !== '' || $this->newAssetAmount !== '') {
            $this->addAssetLine();
        }
        if ($this->newLiabilityCategory !== '' || $this->newLiabilityAmount !== '') {
            $this->addLiabilityLine();
        }

        $validated = $this->validate(
            array_merge(
                $this->rules(),
                $this->lineItemRules('assetLines'),
                $this->lineItemRules('liabilityLines'),
            ),
            messages: [
                'assetLines.*.category.required' => 'Asset category is required.',
                'liabilityLines.*.category.required' => 'Liability category is required.',
            ],
        );

        if ($this->copiedFromDate !== null && $validated['date'] <= $this->copiedFromDate) {
            $this->addError('save', 'Choose a date after the snapshot you copied.');

            return;
        }

        if ($this->dateOccupied($validated['date'])) {
            return;
        }

        $assetTotalPennies = $this->sumLines($validated['assetLines']);
        $liabilityTotalPennies = $this->sumLines($validated['liabilityLines']);

        $data = [
            'user_id' => Auth::id(),
            'date' => $validated['date'],
            'ledger_confirmed' => $this->ledgerConfirmed,
            'assets' => Money::fromPennies($assetTotalPennies),
            'liabilities' => Money::fromPennies($liabilityTotalPennies),
            'net_worth' => Money::fromPennies($assetTotalPennies - $liabilityTotalPennies),
        ];

        $entry = null;

        if ($this->entryId) {
            $entry = NetWorthEntry::where('user_id', $data['user_id'])->find($this->entryId);

            if (!$entry) {
                $this->addError('save', 'Net worth entry not found.');

                return;
            }
        }

        if (!$validated['assetLines'] && !$validated['liabilityLines']) {
            $this->addError('save', 'Add at least one asset or liability before saving.');

            return;
        }

        try {
            DB::transaction(function () use ($entry, $data, $validated): void {
                if ($entry) {
                    $entry->update($data);
                } else {
                    $entry = NetWorthEntry::create($data);
                }

                $this->syncLineItems($entry, $validated['assetLines'], 'asset');
                $this->syncLineItems($entry, $validated['liabilityLines'], 'liability');
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (!$this->dateOccupied($validated['date'])) {
                throw $exception;
            }

            return;
        }

        $this->resetForm();
        $this->resetPage();
        session()->flash('status', 'Net worth entry saved.');
        $this->dispatch('close-networth-modal');
    }

    private function dateOccupied(string $date): bool
    {
        $this->conflictingEntryId = NetWorthEntry::where('user_id', Auth::id())
            ->whereDate('date', $date)
            ->when($this->entryId, fn ($query) => $query->whereKeyNot($this->entryId))
            ->value('id');

        if ($this->conflictingEntryId === null) {
            return false;
        }

        $this->addError('save', 'A snapshot already exists on this date. Edit that snapshot or choose another date.');

        return true;
    }

    public function updatedDate(): void
    {
        $this->ledgerConfirmed = false;
        $this->conflictingEntryId = null;
        $this->resetValidation('save');
    }

    public function openModal(): void
    {
        $this->resetForm();
        $this->dispatch('open-networth-modal');
    }

    public function copyPreviousSnapshot(): void
    {
        if ($this->entryId !== null) {
            return;
        }

        $validated = $this->validate(['date' => $this->rules()['date']]);

        $source = NetWorthEntry::where('user_id', Auth::id())
            ->with('lineItems')
            ->where('date', '<', $validated['date'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        if (!$source) {
            $this->addError('copy', 'No earlier snapshot is available for this date.');

            return;
        }

        $this->fillLinesFromEntry($source);
        $this->copiedFromDate = $source->date->toDateString();
        $this->editingAssetIndex = null;
        $this->editingLiabilityIndex = null;
    }

    public function edit(int $entryId): void
    {
        $entry = NetWorthEntry::where('user_id', Auth::id())->with('lineItems')->findOrFail($entryId);

        $this->resetForm();
        $this->entryId = $entry->id;
        $this->date = $entry->date->toDateString();
        $this->ledgerConfirmed = $entry->ledger_confirmed;
        $this->fillLinesFromEntry($entry);

        $this->dispatch('open-networth-modal');
    }

    private function fillLinesFromEntry(NetWorthEntry $netWorthEntry): void
    {
        $assetLines = $netWorthEntry->lineItems
            ->where('type', 'asset')
            ->map(fn ($item): array => [
                'category' => $item->category,
                'amount' => $item->amount,
            ])->values()->all();

        $liabilityLines = $netWorthEntry->lineItems
            ->where('type', 'liability')
            ->map(fn ($item): array => [
                'category' => $item->category,
                'amount' => $item->amount,
            ])->values()->all();

        $this->assetLines = $assetLines ?: [[
            'category' => 'Assets',
            'amount' => $netWorthEntry->assets,
        ]];

        $this->liabilityLines = $liabilityLines ?: [[
            'category' => 'Liabilities',
            'amount' => $netWorthEntry->liabilities,
        ]];
    }

    public function confirmDelete(int $entryId): void
    {
        $entry = NetWorthEntry::where('user_id', Auth::id())->findOrFail($entryId);

        $this->deletingEntryId = $entry->id;
        $this->deletingEntryDate = $entry->date->format('j M Y');
        $this->dispatch('open-delete-networth-modal');
    }

    public function delete(): void
    {
        if (!$this->deletingEntryId) {
            return;
        }

        NetWorthEntry::where('user_id', Auth::id())
            ->where('id', $this->deletingEntryId)
            ->delete();

        $this->deletingEntryId = null;
        $this->deletingEntryDate = '';
        $this->resetPage();
        session()->flash('status', 'Net worth entry removed.');
        $this->dispatch('close-delete-networth-modal');
    }

    #[Computed]
    public function calculatedNetWorth(): string
    {
        return Money::formatPennies($this->calculatedNetWorthValue);
    }

    #[Computed]
    public function calculatedNetWorthValue(): int
    {
        return $this->assetTotal() - $this->liabilityTotal();
    }

    #[Computed]
    public function assetTotalFormatted(): string
    {
        return Money::formatPennies($this->assetTotal());
    }

    #[Computed]
    public function liabilityTotalFormatted(): string
    {
        return Money::formatPennies($this->liabilityTotal());
    }

    #[Computed]
    public function calculatedNetWorthStyle(): string
    {
        return $this->calculatedNetWorthValue >= 0
            ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-300'
            : 'bg-rose-50 text-rose-700 dark:bg-rose-900/20 dark:text-rose-300';
    }

    public function resetForm(): void
    {
        $this->ledgerConfirmed = false;
        $this->conflictingEntryId = null;
        $this->entryId = null;
        $this->copiedFromDate = null;
        $this->assetLines = [];
        $this->liabilityLines = [];
        $this->newAssetCategory = '';
        $this->newAssetAmount = '';
        $this->newLiabilityCategory = '';
        $this->newLiabilityAmount = '';
        $this->editingAssetIndex = null;
        $this->editingLiabilityIndex = null;
        $this->date = now()->toDateString();

        $this->resetValidation();
        $this->resetErrorBag();
    }

    /**
     * @return array<string, string>
     */
    protected function rules(): array
    {
        return [
            'date' => 'required|date|before_or_equal:today',
        ];
    }

    /** @return string[] */
    private function lineItemRules(string $property): array
    {
        return [
            $property => 'array',
            $property . '.*.category' => 'required|string|max:255',
            $property . '.*.amount' => self::AMOUNT_RULES,
        ];
    }

    /**
     * @param array<mixed, array<string, string>> $lines
     */
    private function sumLines(array $lines): int
    {
        return collect($lines)
            ->sum(fn ($line): int => Money::normalize($line['amount']));
    }

    /**
     * @param array<mixed, array<string, string>> $lines
     */
    private function syncLineItems(NetWorthEntry $netWorthEntry, array $lines, string $type): void
    {
        $netWorthEntry->lineItems()->where('type', $type)->delete();

        $payload = collect($lines)
            ->filter(fn ($line): bool => trim($line['category']) !== '')
            ->map(fn ($line): array => [
                'user_id' => Auth::id(),
                'type' => $type,
                'category' => trim($line['category']),
                'amount' => Money::fromPennies(Money::normalize($line['amount'])),
            ])->all();

        if ($payload) {
            $netWorthEntry->lineItems()->createMany($payload);
        }
    }

    /** @param array<mixed, array<string, string>> $lines */
    private function previewTotal(array $lines): int
    {
        // Only draft totals can contain incomplete inputs. Saving always validates all lines.
        return $this->sumLines(array_filter($lines, static fn (array $line): bool => validator($line, ['amount' => self::AMOUNT_RULES])->passes(),
        ));
    }

    private function assetTotal(): int
    {
        return $this->previewTotal($this->assetLines);
    }

    private function liabilityTotal(): int
    {
        return $this->previewTotal($this->liabilityLines);
    }

    public function addAssetLine(): void
    {
        $this->resetErrorBag(['newAssetCategory', 'newAssetAmount']);

        $validated = $this->validate([
            'newAssetCategory' => 'required|string|max:255',
            'newAssetAmount' => self::AMOUNT_RULES,
        ]);

        $this->assetLines[] = [
            'category' => trim((string) $validated['newAssetCategory']),
            'amount' => Money::fromPennies(Money::normalize((string) $validated['newAssetAmount'])),
        ];

        $this->newAssetCategory = '';
        $this->newAssetAmount = '';
    }

    public function addLiabilityLine(): void
    {
        $this->resetErrorBag(['newLiabilityCategory', 'newLiabilityAmount']);

        $validated = $this->validate([
            'newLiabilityCategory' => 'required|string|max:255',
            'newLiabilityAmount' => self::AMOUNT_RULES,
        ]);

        $this->liabilityLines[] = [
            'category' => trim((string) $validated['newLiabilityCategory']),
            'amount' => Money::fromPennies(Money::normalize((string) $validated['newLiabilityAmount'])),
        ];

        $this->newLiabilityCategory = '';
        $this->newLiabilityAmount = '';
    }

    public function removeAssetLine(int $index): void
    {
        $this->finishOtherLine('assetLines', $this->editingAssetIndex, $index);
        unset($this->assetLines[$index]);
        $this->assetLines = array_values($this->assetLines);
        $this->editingAssetIndex = null;
    }

    public function removeLiabilityLine(int $index): void
    {
        $this->finishOtherLine('liabilityLines', $this->editingLiabilityIndex, $index);
        unset($this->liabilityLines[$index]);
        $this->liabilityLines = array_values($this->liabilityLines);
        $this->editingLiabilityIndex = null;
    }

    public function editAssetLine(int $index): void
    {
        $this->finishOtherLine('assetLines', $this->editingAssetIndex, $index);
        $this->editingAssetIndex = $index;
    }

    public function saveAssetLine(int $index): void
    {
        $this->formatLineAmount('assetLines', $index);
        $this->editingAssetIndex = null;
    }

    public function editLiabilityLine(int $index): void
    {
        $this->finishOtherLine('liabilityLines', $this->editingLiabilityIndex, $index);
        $this->editingLiabilityIndex = $index;
    }

    public function saveLiabilityLine(int $index): void
    {
        $this->formatLineAmount('liabilityLines', $index);
        $this->editingLiabilityIndex = null;
    }

    private function finishOtherLine(string $property, ?int $editing, int $target): void
    {
        if ($editing !== null && $editing !== $target) {
            $this->formatLineAmount($property, $editing);
        }
    }

    private function formatLineAmount(string $property, int $index): void
    {
        if (!isset($this->{$property}[$index])) {
            return;
        }

        $this->validateOnly("{$property}.{$index}.amount", $this->lineItemRules($property));
        $this->{$property}[$index]['amount'] = Money::fromPennies(
            Money::normalize($this->{$property}[$index]['amount']),
        );
    }
}
