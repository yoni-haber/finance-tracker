<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

use App\Models\BankProfile;
use App\Support\BankStatementConfig;
use App\Support\Money;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Str;

readonly class TransactionRowParser
{
    public function __construct(
        private BankProfile $bankProfile,
    ) {}

    /**
     * Parse a single CSV row into transaction data
     *
     * @param array<int, string|null> $row
     * @return array{date: Carbon, description: string, amount: string, external_id: null}|null
     */
    public function parseRow(array $row, ?string &$reason = null): ?array
    {
        $columns = $this->bankProfile->config['columns'] ?? [];

        $date = $this->extractDate($row, $columns['date'] ?? null);
        $description = $this->extractDescription($row, $columns['description'] ?? null);
        $pennies = $this->amountPennies($row, $columns);
        $reason = match (true) {
            !$date instanceof Carbon => 'Invalid date',
            $description === null => 'Missing description',
            mb_strlen($description) > 500 => 'Description exceeds 500 characters',
            $pennies === null || $pennies === 0 || abs($pennies) > 999999999999 => 'Invalid amount',
            default => null,
        };

        if ($reason !== null) {
            return null;
        }

        /** @var Carbon $date */
        /** @var string $description */
        /** @var int $pennies */
        return [
            'date' => $date,
            'description' => $description,
            'amount' => Money::fromPennies($this->bankProfile->isCreditCardStatement() ? -$pennies : $pennies),
            'external_id' => null,
        ];
    }

    /**
     * Extract date from row
     *
     * @param array<int, mixed> $row
     */
    private function extractDate(array $row, ?int $dateIndex): ?Carbon
    {
        if ($dateIndex === null) {
            return null;
        }

        $dateString = trim($row[$dateIndex] ?? '');
        if ($dateString === '' || $dateString === '0') {
            return null;
        }

        return $this->parseDate($dateString);
    }

    /**
     * Extract description from row
     *
     * @param array<int, mixed> $row
     */
    private function extractDescription(array $row, ?int $descriptionIndex): ?string
    {
        if ($descriptionIndex === null) {
            return null;
        }

        $description = $this->normaliseDescription($row[$descriptionIndex] ?? '');

        return $description === '' || $description === '0' ? null : $description;
    }

    /**
     * Parse date from string using supported formats
     */
    private function parseDate(string $dateString): ?Carbon
    {
        $formats = BankStatementConfig::SUPPORTED_DATE_FORMATS;

        // Try profile-specific format first
        if (isset($this->bankProfile->config['date_format'])) {
            array_unshift($formats, $this->bankProfile->config['date_format']);
        }

        foreach ($formats as $format) {
            try {
                $date = Carbon::createFromFormat('!' . $format, $dateString);
                // PHP accepts impossible dates by overflowing into another month.
                if (!Carbon::getLastErrors()) {
                    return $date;
                }
            } catch (Exception) {
                continue;
            }
        }

        return null;
    }

    /**
     * Normalise description text
     */
    private function normaliseDescription(string $description): string
    {
        return Str::squish(Str::upper($description));
    }

    /**
     * @param array<int, string|null> $row
     * @param array<string, int> $columns
     */
    private function amountPennies(array $row, array $columns): ?int
    {
        if (isset($columns['amount'])) {
            return $this->parseAmountString($row[$columns['amount']] ?? '');
        }

        $debit = isset($columns['debit']) ? trim($row[$columns['debit']] ?? '') : '';
        $credit = isset($columns['credit']) ? trim($row[$columns['credit']] ?? '') : '';
        $out = $debit === '' ? 0 : $this->parseAmountString($debit);
        $in = $credit === '' ? 0 : $this->parseAmountString($credit);

        return $in === null || $out === null ? null : $in - $out;
    }

    private function parseAmountString(string $amount): ?int
    {
        $value = trim($amount);
        if (preg_match('/^\((.+)\)$/', $value, $match)) {
            $value = '-' . $match[1];
        }

        // Only strip separators after verifying that they are thousands groups.
        if (!preg_match('/^(?|([+-]?)\s*[£$€¥]?|[£$€¥]([+-]))\s*((?:\d{1,10}|\d{1,3}(?:,\d{3}){1,3})(?:\.\d{1,2})?)$/u', $value, $parts)) {
            return null;
        }

        return Money::normalize($parts[1] . str_replace(',', '', $parts[2]));
    }
}
