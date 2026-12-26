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
     * Lets a signed-in user read their own memberships before choosing an organisation.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function asUser(string $userId, Closure $callback): mixed
    {
        if ($this->organisationId !== null) {
            throw new LogicException('A tenant context is already active.');
        }

        return DB::transaction(function () use ($userId, $callback) {
            DB::select("select set_config('app.user_id', ?, true)", [$userId]);

            return $callback();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $organisationId, Closure $callback, ?string $connection = null, ?string $userId = null): mixed
    {
        if (! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('Organisation ID must be a UUID.');
        }

        if ($this->organisationId !== null) {
            throw new LogicException('A tenant context is already active.');
        }

        $this->organisationId = $organisationId;

        try {
            return DB::connection($connection)->transaction(function () use ($organisationId, $callback, $connection, $userId) {
                DB::connection($connection)->select("select set_config('app.org_id', ?, true)", [$organisationId]);
                if ($userId !== null) {
                    DB::connection($connection)->select("select set_config('app.user_id', ?, true)", [$userId]);
                }

                return $callback();
            });
        } finally {
            $this->organisationId = null;
        }
    }
}
