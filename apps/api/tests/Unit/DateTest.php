<?php

use App\Support\Dates\Instant;
use App\Support\Dates\PlainDate;

it('rejects dates that do not exist', fn (string $value) => PlainDate::parse($value))
    ->with(['2027-02-29', '2027-13-01', '2027-1-1', 'tomorrow'])->throws(InvalidArgumentException::class);

it('clamps month arithmetic to the end of the month', function () {
    expect((string) PlainDate::parse('2027-01-31')->addMonths(1))->toBe('2027-02-28')
        ->and((string) PlainDate::parse('2028-01-31')->addMonths(1))->toBe('2028-02-29')
        ->and((string) PlainDate::parse('2027-03-31')->addMonths(-1))->toBe('2027-02-28');
});

it('stores instants in UTC and requires an offset', function () {
    expect(Instant::parse('2027-01-01T00:30:00+01:00')->jsonSerialize())->toBe('2026-12-31T23:30:00Z');
    Instant::parse('2027-01-01T00:30:00');
})->throws(InvalidArgumentException::class);

it('gives the calendar date in a property time zone', function () {
    $instant = Instant::parse('2026-12-31T23:30:00Z');
    expect((string) PlainDate::fromInstant($instant, 'Africa/Lagos'))->toBe('2027-01-01')
        ->and((string) PlainDate::fromInstant($instant, 'America/New_York'))->toBe('2026-12-31');
});
