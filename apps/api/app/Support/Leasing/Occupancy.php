<?php

namespace App\Support\Leasing;

/**
 * A unit covered today by a lease is occupied, whatever was set by hand. Otherwise its own
 * status stands. Worked out when read, so it follows the calendar without a scheduled job.
 */
final class Occupancy
{
    /** SQL giving the status of a row of `units`. Takes today's date twice as bindings. */
    public const SQL = 'case when exists (select 1 from leases l where l.organisation_id = units.organisation_id '
        ."and l.unit_id = units.id and l.status <> 'draft' and l.starts_on <= ? "
        ."and coalesce(l.terminated_on, l.ends_on, 'infinity') >= ?) then 'occupied' else units.status end";

    /** @return array{string, string} */
    public static function bindings(): array
    {
        $today = now()->toDateString();

        return [$today, $today];
    }
}
