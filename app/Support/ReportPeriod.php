<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

final class ReportPeriod
{
    public const array LABELS = [
        '3_months' => 'Last 3 Months',
        '6_months' => 'Last 6 Months',
        '12_months' => 'Last 12 Months',
        'ytd' => 'Year to Date',
    ];

    public static function monthCount(string $range, CarbonImmutable $currentMonth): int
    {
        return match ($range) {
            '3_months' => 3,
            '6_months' => 6,
            'ytd' => $currentMonth->month,
            default => 12,
        };
    }
}
