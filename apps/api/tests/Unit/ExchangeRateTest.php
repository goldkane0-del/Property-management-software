<?php

use App\Support\Dates\PlainDate;
use App\Support\Money\ExchangeRate;
use App\Support\Money\Money;

function rate(string $base, string $quote, string $value): ExchangeRate
{
    return ExchangeRate::of($base, $quote, $value, PlainDate::parse('2027-01-31'), 'test');
}

it('converts between currencies with different minor units', function () {
    expect(rate('USD', 'JPY', '150.5')->convert(Money::ofMinor(1000, 'USD'))->amount)->toBe(1505)
        ->and(rate('USD', 'KWD', '0.307')->convert(Money::ofMinor(1000, 'USD'))->amount)->toBe(3070)
        ->and(rate('USD', 'NGN', '1500')->convert(Money::ofMinor(1, 'USD'))->amount)->toBe(1500);
});

it('rejects rates that are not positive or too precise', function (string $value) {
    rate('USD', 'NGN', $value);
})->with(['0', '-1', '1.00000000001', 'abc'])->throws(InvalidArgumentException::class);

it('rejects money in the wrong currency', fn () => rate('USD', 'NGN', '1500')->convert(Money::ofMinor(1, 'EUR')))
    ->throws(InvalidArgumentException::class);
