<?php

namespace App\Support\Health;

use Illuminate\Support\Facades\Redis;

/** Last-seen times written by the scheduler and by a job the worker processes. */
final class Heartbeat
{
    public const MAX_AGE_SECONDS = 150;

    public function beat(string $name): void
    {
        Redis::set("heartbeat:{$name}", (string) now()->getTimestamp());
    }

    public function isFresh(string $name): bool
    {
        $seen = Redis::get("heartbeat:{$name}");

        return is_numeric($seen) && now()->getTimestamp() - (int) $seen <= self::MAX_AGE_SECONDS;
    }
}
