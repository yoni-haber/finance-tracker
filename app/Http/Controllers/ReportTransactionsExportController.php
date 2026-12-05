<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\TransactionReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportTransactionsExportController
{
    public function __invoke(Request $request): StreamedResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        $userId = $user->id;
        $range = $request->query('range', '12_months');
        $mode = $request->query('mode', 'recorded');
        abort_unless(is_string($range) && isset(ReportPeriod::LABELS[$range]) && in_array($mode, ['recorded', 'projected'], true), 404);

        $currentMonth = CarbonImmutable::today()->startOfMonth();
        $firstMonth = $currentMonth->subMonths(ReportPeriod::monthCount($range, $currentMonth) - 1);
        $end = $currentMonth->subDay();

        return response()->streamDownload(static function () use ($userId, $firstMonth, $currentMonth, $end, $mode): void {
            $output = fopen('php://output', 'w');
            assert(is_resource($output));

            fputcsv($output, ['date', 'transaction_id', 'type', 'amount_gbp', 'category_id', 'category', 'parent_category_id', 'parent_category', 'expense_treatment', 'entry_status'], escape: '');
            if ($firstMonth->lessThan($currentMonth)) {
                $transactions = $mode === 'projected'
                    ? TransactionReport::projectedForRange($userId, $firstMonth, $end)
                    : TransactionReport::recordedForRange($userId, $firstMonth, $end);

                foreach ($transactions->sortBy('date') as $transaction) {
                    $category = $transaction->category;
                    $parent = $category?->parent;

                    fputcsv($output, [
                        $transaction->date->toDateString(),
                        $transaction->id,
                        $transaction->type,
                        $transaction->amount,
                        $category?->id,
                        self::spreadsheetLabel($category->name ?? ''),
                        $parent?->id,
                        self::spreadsheetLabel($parent->name ?? ''),
                        $transaction->type === Transaction::TYPE_EXPENSE ? ($category?->effectiveExpenseTreatment() ?? Category::TREATMENT_SPENDING) : '',
                        $transaction->getAttribute('projected') ? 'recurring_schedule' : 'recorded',
                    ], escape: '');
                }
            }

            fclose($output);
        }, 'transactions-' . $mode . '-through-' . $end->format('Y-m') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function spreadsheetLabel(string $label): string
    {
        return preg_match('/^(?:[\x00-\x20]*[=+@-]|[\t\r\n])/', $label) === 1 ? "'" . $label : $label;
    }
}
