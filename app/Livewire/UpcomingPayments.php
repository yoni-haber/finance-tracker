<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Category;
use App\Models\PlannedPayment;
use App\Models\Transaction;
use App\Support\PlannedPayments;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Upcoming Payments')]
class UpcomingPayments extends Component
{
    #[Locked]
    public ?int $recordingId = null;

    #[Locked]
    public string $recordingDue = '';

    #[Locked]
    public string $recordingName = '';

    public string $paidOn = '';

    public string $paidAmount = '';

    public ?int $paidCategory = null;

    #[Locked]
    public ?int $editingId = null;

    /** @var array<string, int|string> */
    #[Locked]
    public array $originalSchedule = [];

    public string $name = '';

    public ?string $note = null;

    public string $amount = '';

    public string $due_on = '';

    public string $frequency = 'once';

    public ?int $deletingId = null;

    public string $deletingName = '';

    public string $status = '';

    public string $notice = '';

    /** @var array{id: int, name: string, due: string}|null */
    #[Locked]
    public ?array $undoPayment = null;

    public function openCreate(): void
    {
        $this->resetForm();
        $this->clearFeedback();
        $this->due_on = today()->toDateString();
        $this->dispatch('open-planned-payment-modal');
    }

    public function edit(int $id): void
    {
        $plannedPayment = $this->ownedPayment($id);
        $this->resetForm();
        $this->clearFeedback();
        $this->editingId = $id;
        $this->name = $plannedPayment->name;
        $this->note = $plannedPayment->note;
        $this->amount = $plannedPayment->amount;
        $this->due_on = $plannedPayment->nextDueDate()?->toDateString() ?? $plannedPayment->first_due_on->toDateString();
        $this->frequency = $plannedPayment->frequency;
        $this->originalSchedule = [
            'date' => $this->due_on, 'frequency' => $this->frequency,
            'completed' => $plannedPayment->completed_occurrences,
            'anchor' => $plannedPayment->first_due_on->toDateString(),
        ];
        $this->dispatch('open-planned-payment-modal');
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/'],
            'due_on' => ['required', 'date_format:Y-m-d'],
            'frequency' => ['required', Rule::in(['once', 'quarterly', 'yearly'])],
        ]);

        $data['name'] = trim($data['name']);
        $note = trim($data['note'] ?? '');
        $data['note'] = $note === '' ? null : $note;

        if ($this->editingId === null) {
            PlannedPayment::create([
                'user_id' => Auth::id(),
                'name' => $data['name'],
                'note' => $data['note'],
                'amount' => $data['amount'],
                'first_due_on' => $data['due_on'],
                'frequency' => $data['frequency'],
            ]);
            $this->status = 'Payment plan added.';
        } else {
            DB::transaction(function () use ($data): void {
                $payment = PlannedPayment::where('user_id', Auth::id())->lockForUpdate()->findOrFail($this->editingId);
                // A note or amount edit must leave another tab's schedule untouched.
                if ($data['frequency'] !== $this->originalSchedule['frequency'] || $data['due_on'] !== $this->originalSchedule['date']) {
                    if ($payment->completed_occurrences !== $this->originalSchedule['completed']
                        || $payment->frequency !== $this->originalSchedule['frequency']
                        || $payment->first_due_on->toDateString() !== $this->originalSchedule['anchor']) {
                        throw ValidationException::withMessages(['due_on' => 'This schedule changed. Reopen the plan before editing its dates.']);
                    }

                    $payment->fill(['first_due_on' => $data['due_on'], 'frequency' => $data['frequency'], 'completed_occurrences' => 0]);
                }

                $payment->update(['name' => $data['name'], 'note' => $data['note'], 'amount' => $data['amount']]);
            });
            $this->status = 'Payment plan updated.';
        }

        $this->undoPayment = null;
        $this->resetForm();
        $this->dispatch('close-planned-payment-modal');
    }

    public function markDone(int $id, string $expectedDue): void
    {
        $this->complete($id, $expectedDue);
    }

    public function openRecord(int $id, string $expectedDue): void
    {
        $payment = $this->ownedPayment($id);
        $this->clearFeedback();
        if ($payment->nextDueDate()?->toDateString() !== $expectedDue) {
            $this->showCurrentSchedule($payment);

            return;
        }

        $this->resetValidation();
        $this->recordingId = $id;
        $this->recordingDue = $expectedDue;
        $this->recordingName = $payment->name;
        $this->paidAmount = $payment->amount;
        $this->paidOn = today()->toDateString();
        $this->paidCategory = null;
        $this->dispatch('open-record-payment');
    }

    public function recordPayment(): void
    {
        if ($this->recordingId === null) {
            return;
        }

        $this->validate([
            'paidAmount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/'],
            'paidOn' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'paidCategory' => ['nullable', Rule::exists('categories', 'id')->where('user_id', Auth::id())->where('type', 'expense')],
        ]);

        $this->complete($this->recordingId, $this->recordingDue, [
            'date' => $this->paidOn,
            'amount' => $this->paidAmount,
            'category_id' => $this->paidCategory,
        ]);
        $this->recordingId = null;
        $this->dispatch('close-record-payment');
    }

    /** @param array{date: string, amount: string, category_id: ?int}|null $expense */
    private function complete(int $id, string $expectedDue, ?array $expense = null): void
    {
        $this->clearFeedback();
        DB::transaction(function () use ($id, $expectedDue, $expense): void {
            $payment = PlannedPayment::where('user_id', Auth::id())->lockForUpdate()->findOrFail($id);
            if ($payment->nextDueDate()?->toDateString() !== $expectedDue) {
                $this->showCurrentSchedule($payment);

                return;
            }

            if ($expense !== null) {
                Transaction::create($expense + [
                    'description' => $payment->name,
                    'user_id' => Auth::id(),
                    'type' => 'expense',
                    'is_recurring' => false,
                ]);
            }

            $payment->increment('completed_occurrences');
            $this->status = $expense === null ? 'Payment marked done.' : 'Payment marked done and transaction recorded.';
            $this->undoPayment = $expense === null ? ['id' => $id, 'name' => $payment->name, 'due' => $expectedDue] : null;
        });
    }

    public function undo(int $id): void
    {
        $undo = $this->undoPayment;
        abort_unless($undo && $undo['id'] === $id, 404);
        $this->clearFeedback();
        DB::transaction(function () use ($id, $undo): void {
            $payment = PlannedPayment::where('user_id', Auth::id())->lockForUpdate()->findOrFail($id);
            // A second tab may have advanced the same plan since Mark done.
            if ($payment->completed_occurrences === 0 || $payment->dueDateForOccurrence($payment->completed_occurrences - 1)->toDateString() !== $undo['due']) {
                $this->showCurrentSchedule($payment);

                return;
            }
            $payment->decrement('completed_occurrences');
            $this->status = 'Payment plan restored.';
        });
        $this->undoPayment = null;
    }

    public function confirmDelete(int $id): void
    {
        $plannedPayment = $this->ownedPayment($id);
        $this->clearFeedback();
        $this->deletingId = $id;
        $this->deletingName = $plannedPayment->name;
        $this->dispatch('open-delete-planned-payment-modal');
    }

    public function delete(): void
    {
        if ($this->deletingId === null) {
            return;
        }

        $this->ownedPayment($this->deletingId)->delete();
        $this->resetDelete();
        $this->status = 'Payment plan deleted.';
        $this->undoPayment = null;
        $this->dispatch('close-delete-planned-payment-modal');
    }

    private function clearFeedback(): void
    {
        $this->reset('status', 'notice');
    }

    private function showCurrentSchedule(PlannedPayment $payment): void
    {
        $next = $payment->nextDueDate();
        $this->notice = $next instanceof CarbonImmutable
            ? "{$payment->name} has already moved. Next payment due " . $next->format('j M Y') . '.'
            : "{$payment->name} has already been completed.";
    }

    public function resetForm(): void
    {
        $this->reset('editingId', 'originalSchedule', 'name', 'note', 'amount', 'due_on', 'frequency');
        $this->resetValidation();
    }

    public function resetDelete(): void
    {
        $this->deletingId = null;
        $this->deletingName = '';
    }

    public function render(): View
    {
        $userId = (int) Auth::id();

        return view('livewire.upcoming-payments', [
            'expenseCategories' => $this->recordingId
                ? Category::forUser($userId)->expense()->parents()->with('children')->orderBy('name')->get()
                : collect(),
            'payments' => PlannedPayments::nextTwelveMonths($userId),
        ]);
    }

    private function ownedPayment(int $id): PlannedPayment
    {
        return PlannedPayment::where('user_id', Auth::id())->findOrFail($id);
    }
}
