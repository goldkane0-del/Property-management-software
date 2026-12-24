<?php

use App\Support\Money\Currency;
use App\Support\Money\Money;

it('knows 0, 2 and 3 decimal currencies', function (string $code, int $exponent) {
    expect(Currency::of($code)->exponent)->toBe($exponent);
})->with([['JPY', 0], ['NGN', 2], ['USD', 2], ['KWD', 3]]);

it('rejects unknown currencies', fn () => Currency::of('XXX'))->throws(InvalidArgumentException::class);

it('parses and formats exactly', function (string $input, string $code, int $minor, string $output) {
    $money = Money::parse($input, $code);
    expect($money->amount)->toBe($minor)->and($money->toDecimalString())->toBe($output);
})->with([
    ['1500', 'JPY', 1500, '1500'],
    ['0.1', 'USD', 10, '0.10'],
    ['-12.34', 'NGN', -1234, '-12.34'],
    ['1.005', 'KWD', 1005, '1.005'],
]);

it('refuses input it would have to round or guess', function (string $input, string $code) {
    Money::parse($input, $code);
})->with([['1.5', 'JPY'], ['1.001', 'USD'], ['1e3', 'USD'], ['1,000', 'USD'], ['', 'USD']])
    ->throws(InvalidArgumentException::class);

it('refuses to mix currencies', fn () => Money::ofMinor(1, 'USD')->add(Money::ofMinor(1, 'NGN')))
    ->throws(InvalidArgumentException::class);

it('detects overflow instead of losing precision', fn () => Money::ofMinor(PHP_INT_MAX, 'USD')->add(Money::ofMinor(1, 'USD')))
    ->throws(OverflowException::class);

it('rounds according to the chosen mode', function () {
    $money = Money::ofMinor(25, 'USD');
    expect($money->multiply('0.5')->amount)->toBe(13)
        ->and($money->multiply('0.5', RoundingMode::HalfEven)->amount)->toBe(12);
});

it('allocates without losing a minor unit', function (int $amount, array $weights, array $expected) {
    $shares = array_map(fn (Money $m) => $m->amount, Money::ofMinor($amount, 'USD')->allocate($weights));
    expect($shares)->toBe($expected)->and(array_sum($shares))->toBe($amount);
})->with([
    [100, [1, 1, 1], [34, 33, 33]],
    [-100, [1, 1, 1], [-34, -33, -33]],
    [5, [3, 7], [2, 3]],
    [101, [50, 0, 50], [51, 0, 50]],
]);

it('serialises as minor units and currency', function () {
    expect(json_encode(Money::ofMinor(150000, 'NGN')))->toBe('{"amount":150000,"currency":"NGN"}');
});
