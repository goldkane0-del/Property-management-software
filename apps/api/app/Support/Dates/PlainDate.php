<?php

namespace App\Support\Dates;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/** A calendar date with no time or time zone, used for lease and due dates. */
final readonly class PlainDate implements JsonSerializable, Stringable
{
    private function __construct(private DateTimeImmutable $value) {}

    public static function parse(string $value): self
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Not a calendar date (YYYY-MM-DD): {$value}");
        }

        return new self($date);
    }

    /** The calendar date of an instant as seen in a given time zone. */
    public static function fromInstant(Instant $instant, string $timeZone): self
    {
        return self::parse($instant->value->setTimezone(new DateTimeZone($timeZone))->format('Y-m-d'));
    }

    public function addDays(int $days): self
    {
        return new self($this->value->modify(sprintf('%+d days', $days)));
    }

    /** Adds months, clamping to the last day: 31 January plus one month is the end of February. */
    public function addMonths(int $months): self
    {
        $first = $this->value->modify('first day of this month')->modify(sprintf('%+d months', $months));
        $day = min((int) $this->value->format('j'), (int) $first->format('t'));

        return new self($first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day));
    }

    public function compare(self $other): int
    {
        return $this->value <=> $other->value;
    }

    public function __toString(): string
    {
        return $this->value->format('Y-m-d');
    }

    public function jsonSerialize(): string
    {
        return (string) $this;
    }
}
