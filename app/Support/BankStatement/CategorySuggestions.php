<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

use App\Models\BankStatementImport;
use App\Models\Category;
use App\Models\ImportedTransaction;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class CategorySuggestions
{
    /**
     * @param Collection<int, ImportedTransaction> $rows
     * @return array<int, array{id: int, name: string}>
     */
    public static function forRows(BankStatementImport $import, Collection $rows): array
    {
        $categories = Category::forUser($import->user_id)->get(['id', 'name', 'type'])->keyBy('id');
        $staged = $import->importedTransactions()->whereNotNull('category_id')
            ->latest('updated_at')->orderByDesc('id')->get(['description', 'category_id']);
        $previous = Transaction::forUser($import->user_id)->whereNotNull('category_id')
            ->orderByDesc('id')->limit(500)->get(['description', 'category_id']);

        // First match wins. Staged choices take precedence over ledger history.
        $index = [];
        foreach ([$staged, $previous] as $source) {
            foreach ($source as $item) {
                $category = $categories->get($item->category_id);
                if ($category) {
                    $key = Str::squish(Str::upper((string) $item->description));
                    $index[$category->type][$key] ??= ['id' => $category->id, 'name' => $category->name];
                }
            }
        }

        $suggestions = [];
        foreach ($rows as $row) {
            if ($row->category_id !== null) {
                continue;
            }
            $type = Money::normalize($row->amount) < 0 ? Transaction::TYPE_EXPENSE : Transaction::TYPE_INCOME;
            $key = Str::squish(Str::upper($row->description));
            if (isset($index[$type][$key])) {
                $suggestions[$row->id] = $index[$type][$key];
            }
        }

        return $suggestions;
    }
}
