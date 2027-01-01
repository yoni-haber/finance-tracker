<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\NetWorthEntry;
use Carbon\CarbonImmutable;

/** @phpstan-type Movement array{amount: int, percent: ?float} */
final class NetWorthSummary
{
    /** @return array{latest: ?NetWorthEntry, change: ?array{since: string, assets: Movement, liabilities: Movement, netWorth: Movement}} */
    public static function forUser(int $userId, ?CarbonImmutable $through = null, ?CarbonImmutable $asOf = null): array
    {
        $snapshots = NetWorthEntry::where('user_id', $userId)
            ->where('date', '<=', ($asOf ?? ($through?->isPast() ? $through : today()))->toDateString())
            ->orderByDesc('date')
            ->orderByDesc('id');

        $entries = $snapshots->limit(2)->get();
        $latest = $entries->first();
        $previous = $entries->get(1);
        $change = null;
        if ($latest && $previous) {
            // Additional snapshots this month shouldn't displace last month's closing figures.
            if ($previous->date->isSameMonth($latest->date)) {
                $start = $latest->date->copy()->startOfMonth();
                $previous = $snapshots->whereDate('date', '>=', $start->copy()->subMonth())
                    ->whereDate('date', '<', $start)->first() ?? $previous;
            }

            $change = [
                'since' => $previous->date->format('j M Y'),
                'assets' => self::movement($latest->assets, $previous->assets),
                'liabilities' => self::movement($latest->liabilities, $previous->liabilities),
                'netWorth' => self::movement($latest->net_worth, $previous->net_worth),
            ];
        }

        return ['latest' => $latest, 'change' => $change];
    }

    /** @return Movement */
    private static function movement(string $current, string $previous): array
    {
        $base = Money::normalize($previous);
        $amount = Money::normalize($current) - $base;

        return [
            'amount' => $amount,
            'percent' => $base > 0 ? round($amount * 100 / $base, 2) : null,
        ];
    }
}
