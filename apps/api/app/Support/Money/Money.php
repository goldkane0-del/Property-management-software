<?php

namespace App\Support\Money;

use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use RoundingMode;

/** An exact amount held as an integer number of minor units. Floating point is never used. */
final readonly class Money implements JsonSerializable
{
    private function __construct(public int $amount, public Currency $currency) {}

    public static function ofMinor(int $amount, string|Currency $currency): self
    {
        return new self($amount, $currency instanceof Currency ? $currency : Currency::of($currency));
    }

    /** Parses a plain decimal string such as "-1500.25". Excess decimal places are rejected, not rounded. */
    public static function parse(string $value, string|Currency $currency): self
    {
        $currency = $currency instanceof Currency ? $currency : Currency::of($currency);

        if (preg_match('/^-?\d+(\.\d+)?$/D', $value) !== 1) {
            throw new InvalidArgumentException("Not a decimal amount: {$value}");
        }

        $decimals = str_contains($value, '.') ? strlen($value) - strpos($value, '.') - 1 : 0;
        if ($decimals > $currency->exponent) {
            throw new InvalidArgumentException("{$currency->code} allows {$currency->exponent} decimal places.");
        }

        return new self(self::toInt(bcmul($value, self::factor($currency), 0)), $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(self::toInt(bcadd((string) $this->amount, (string) $other->amount, 0)), $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self(self::toInt(bcsub((string) $this->amount, (string) $other->amount, 0)), $this->currency);
    }

    /** @param numeric-string $multiplier */
    public function multiply(string $multiplier, RoundingMode $mode = RoundingMode::HalfAwayFromZero): self
    {
        $exact = bcmul((string) $this->amount, $multiplier, 20);

        return new self(self::toInt(bcround($exact, 0, $mode)), $this->currency);
    }

    /**
     * Splits the amount by integer weights without creating or losing a minor unit.
     * Leftover units go to the shares with the largest remainders, earliest first.
     *
     * @param  list<int>  $weights
     * @return list<self>
     */
    public function allocate(array $weights): array
    {
        if ($weights === [] || min($weights) < 0 || array_sum($weights) === 0) {
            throw new InvalidArgumentException('Weights must be non-negative and not all zero.');
        }

        $total = (string) array_sum($weights);
        $sign = $this->amount < 0 ? -1 : 1;
        $absolute = ltrim((string) $this->amount, '-');
        $shares = [];
        $remainders = [];
        $left = $absolute;

        foreach ($weights as $i => $weight) {
            $product = bcmul($absolute, (string) $weight, 0);
            $shares[$i] = bcdiv($product, $total, 0);
            $remainders[$i] = (int) bcmod($product, $total);
            $left = bcsub($left, $shares[$i], 0);
        }

        $order = array_keys($weights);
        usort($order, fn (int $a, int $b) => [$remainders[$b], $a] <=> [$remainders[$a], $b]);

        foreach (array_slice($order, 0, (int) $left) as $i) {
            $shares[$i] = bcadd($shares[$i], '1', 0);
        }

        return array_map(fn (string $share) => new self($sign * self::toInt($share), $this->currency), $shares);
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount && $this->currency->equals($other->currency);
    }

    public function toDecimalString(): string
    {
        return bcdiv((string) $this->amount, self::factor($this->currency), $this->currency->exponent);
    }

    /** @return array{amount: int, currency: string} */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency->code];
    }

    private function assertSameCurrency(self $other): void
    {
        if (! $this->currency->equals($other->currency)) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency->code} and {$other->currency->code}.");
        }
    }

    /** @return numeric-string */
    private static function factor(Currency $currency): string
    {
        return bcpow('10', (string) $currency->exponent, 0);
    }

    private static function toInt(string $value): int
    {
        if (bccomp($value, (string) PHP_INT_MAX, 0) > 0 || bccomp($value, (string) PHP_INT_MIN, 0) < 0) {
            throw new OverflowException('Amount is outside the supported range.');
        }

        return (int) $value;
    }
}
