<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Category;
use App\Models\PlannedPayment;
use App\Models\Transaction;
use App\Support\PlannedPayments;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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

    public ?int $editingId = null;

    public string $name = '';

    public ?string $note = null;

    public string $amount = '';

    public string $due_on = '';

    public string $frequency = 'once';

    public ?int $deletingId = null;

    public string $deletingName = '';

    public string $status = '';

    public ?int $statusUndoId = null;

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
            $payment = $this->ownedPayment($this->editingId);
            $scheduleChanged = $data['frequency'] !== $payment->frequency
                || $data['due_on'] !== ($payment->nextDueDate()?->toDateString() ?? $payment->first_due_on->toDateString());
            $payment->fill(['name' => $data['name'], 'note' => $data['note'], 'amount' => $data['amount']]);
            if ($scheduleChanged) {
                $payment->fill([
                    'first_due_on' => $data['due_on'],
                    'frequency' => $data['frequency'],
                    'completed_occurrences' => 0,
                ]);
            }

            $payment->save();
            $this->status = 'Payment plan updated.';
        }

        $this->statusUndoId = null;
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
            $this->status = 'This payment has already moved to another date.';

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
        $completed = DB::transaction(function () use ($id, $expectedDue, $expense): bool {
            $payment = PlannedPayment::where('user_id', Auth::id())->lockForUpdate()->findOrFail($id);
            if ($payment->nextDueDate()?->toDateString() !== $expectedDue) {
                return false;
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

            return true;
        });
        $this->status = $completed ? ($expense === null ? 'Payment marked done.' : 'Payment marked done and transaction recorded.') : 'This payment has already moved to another date.';
        $this->statusUndoId = $completed && $expense === null ? $id : null;
    }

    public function undo(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $payment = PlannedPayment::where('user_id', Auth::id())->lockForUpdate()->findOrFail($id);
            if ($payment->completed_occurrences > 0) {
                $payment->decrement('completed_occurrences');
            }
        });
        $this->status = 'Payment plan restored.';
        $this->statusUndoId = null;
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
        $this->statusUndoId = null;
        $this->dispatch('close-delete-planned-payment-modal');
    }

    private function clearFeedback(): void
    {
        $this->reset('status', 'statusUndoId');
    }

    public function resetForm(): void
    {
        $this->reset('editingId', 'name', 'note', 'amount', 'due_on', 'frequency');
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
