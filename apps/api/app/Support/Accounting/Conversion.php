<?php

namespace App\Support\Accounting;

use App\Support\Money\Currency;
use OverflowException;
use RoundingMode;

/** Converts minor units between currencies at a stored rate, exactly. */
final class Conversion
{
    /** @param numeric-string $rate Units of the target currency for one unit of the source. */
    public static function toBase(int $amount, string $from, string $base, string $rate, string $rounding): int
    {
        $shift = Currency::of($base)->exponent - Currency::of($from)->exponent;
        $exact = bcmul((string) $amount, $rate, 14);
        $factor = bcpow('10', (string) abs($shift), 0);
        $exact = $shift >= 0 ? bcmul($exact, $factor, 14) : bcdiv($exact, $factor, 14);
        $rounded = bcround($exact, 0, $rounding === 'half_even' ? RoundingMode::HalfEven : RoundingMode::HalfAwayFromZero);
        if (bccomp($rounded, (string) PHP_INT_MAX, 0) > 0 || bccomp($rounded, (string) PHP_INT_MIN, 0) < 0) {
            throw new OverflowException('Amount is outside the supported range.');
        }

        return (int) $rounded;
    }
}
