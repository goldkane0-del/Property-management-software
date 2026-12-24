<?php

namespace App\Support\Dates;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;

/** A point in time, always held in UTC. */
final readonly class Instant implements JsonSerializable
{
    private function __construct(public DateTimeImmutable $value) {}

    /** Requires an explicit offset, for example 2027-01-31T09:00:00+01:00. */
    public static function parse(string $value): self
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            throw new InvalidArgumentException("Not an ISO 8601 time with an offset: {$value}");
        }

        PlainDate::parse(substr($value, 0, 10));

        return new self((new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC')));
    }

    public function jsonSerialize(): string
    {
        return $this->value->format('Y-m-d\TH:i:s\Z');
    }
}
