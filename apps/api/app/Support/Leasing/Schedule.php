<?php

namespace App\Support\Leasing;

use Carbon\CarbonImmutable;

/**
 * The periods of a lease and what falls due in each, in minor units. Periods are counted from
 * the start date and are due on their first day. A final part period is charged by the day.
 */
final class Schedule
{
    private const LIMIT = 600;

    /**
     * @param  array<string, int>  $rentChanges  New rent by the date it takes effect.
     * @return list<array{due_on: string, period_end: string, rent: int, charges: int, total: int, part_period: bool}>
     */
    public static function build(string $start, string $until, ?string $lastDay, string $frequency, int $rent, int $charges, array $rentChanges = []): array
    {
        ksort($rentChanges);
        $first = CarbonImmutable::parse($start);
        $rows = [];
        for ($n = 0; $n < self::LIMIT; $n++) {
            $from = self::step($first, $frequency, $n);
            $next = self::step($first, $frequency, $n + 1);
            if ($from->toDateString() > ($lastDay ?? $until)) {
                break;
            }
            $amount = $rent;
            foreach ($rentChanges as $date => $changed) {
                if ($date <= $from->toDateString()) {
                    $amount = $changed;
                }
            }
            $end = $next->subDay()->toDateString();
            $part = $lastDay !== null && $lastDay < $end;
            $full = (int) $from->diffInDays($next);
            $days = $part ? (int) $from->diffInDays(CarbonImmutable::parse($lastDay)) + 1 : $full;
            // Rounded half up, in whole numbers only.
            $share = fn (int $value): int => intdiv(2 * $value * $days + $full, 2 * $full);
            $rows[] = [
                'due_on' => $from->toDateString(),
                'period_end' => $part ? $lastDay : $end,
                'rent' => $share($amount),
                'charges' => $share($charges),
                'total' => $share($amount) + $share($charges),
                'part_period' => $part,
            ];
        }

        return $rows;
    }

    private static function step(CarbonImmutable $first, string $frequency, int $n): CarbonImmutable
    {
        return match ($frequency) {
            'weekly' => $first->addWeeks($n),
            'quarterly' => $first->addMonthsNoOverflow(3 * $n),
            'yearly' => $first->addMonthsNoOverflow(12 * $n),
            default => $first->addMonthsNoOverflow($n),
        };
    }
}
