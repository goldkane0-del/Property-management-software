<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Runs work for one organisation. The setting is local to a transaction, so it cannot
 * survive on a pooled connection. Never call external services inside the callback.
 */
final class TenantContext
{
    private ?string $organisationId = null;

    public function organisationId(): ?string
    {
        return $this->organisationId;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $organisationId, Closure $callback, ?string $connection = null): mixed
    {
        if (! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('Organisation ID must be a UUID.');
        }

        if ($this->organisationId !== null) {
            throw new LogicException('A tenant context is already active.');
        }

        $this->organisationId = $organisationId;

        try {
            return DB::connection($connection)->transaction(function () use ($organisationId, $callback, $connection) {
                DB::connection($connection)->select("select set_config('app.org_id', ?, true)", [$organisationId]);

                return $callback();
            });
        } finally {
            $this->organisationId = null;
        }
    }
}
