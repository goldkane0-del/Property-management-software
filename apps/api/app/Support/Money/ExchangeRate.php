<?php

namespace App\Support\Money;

use App\Support\Dates\PlainDate;
use InvalidArgumentException;
use RoundingMode;

/** One unit of the base currency equals `rate` units of the quote currency. Matches numeric(20,10). */
final readonly class ExchangeRate
{
    /** @param numeric-string $rate */
    private function __construct(
        public Currency $base,
        public Currency $quote,
        public string $rate,
        public PlainDate $date,
        public string $source,
    ) {}

    public static function of(string $base, string $quote, string $rate, PlainDate $date, string $source): self
    {
        if (preg_match('/^\d{1,10}(\.\d{1,10})?$/D', $rate) !== 1 || bccomp($rate, '0', 10) !== 1) {
            throw new InvalidArgumentException('Rate must be positive with at most 10 digits on each side of the point.');
        }

        if ($base === $quote && bccomp($rate, '1', 10) !== 0) {
            throw new InvalidArgumentException('A currency converts to itself at 1.');
        }

        return new self(Currency::of($base), Currency::of($quote), $rate, $date, $source);
    }

    public function convert(Money $money, RoundingMode $mode = RoundingMode::HalfAwayFromZero): Money
    {
        if (! $money->currency->equals($this->base)) {
            throw new InvalidArgumentException("This rate converts {$this->base->code}, not {$money->currency->code}.");
        }

        $major = bcmul($money->toDecimalString(), $this->rate, 20);
        $minor = bcmul($major, bcpow('10', (string) $this->quote->exponent, 0), 20);

        return Money::ofMinor((int) bcround($minor, 0, $mode), $this->quote);
    }
}
