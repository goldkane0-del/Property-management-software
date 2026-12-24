<?php

namespace App\Support\Health;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class HealthCheck
{
    public function __construct(private readonly Heartbeat $heartbeat) {}

    /**
     * Only pass or fail is returned; causes go to the log, never to the public response.
     *
     * @return array<string, 'ok'|'fail'>
     */
    public function run(): array
    {
        return [
            'database' => $this->check('database', fn () => DB::select('select 1') !== []),
            'redis' => $this->check('redis', fn () => (bool) Redis::ping()),
            'queue' => $this->check('queue', fn () => $this->heartbeat->isFresh('queue')),
            'scheduler' => $this->check('scheduler', fn () => $this->heartbeat->isFresh('scheduler')),
            'storage' => $this->check('storage', function () {
                $path = 'health/'.Str::uuid();
                $disk = Storage::disk('s3');
                try {
                    return $disk->put($path, 'ok') && $disk->get($path) === 'ok';
                } finally {
                    $disk->delete($path);
                }
            }),
        ];
    }

    /**
     * @param  callable(): bool  $probe
     * @return 'ok'|'fail'
     */
    private function check(string $name, callable $probe): string
    {
        try {
            if (! $probe()) {
                throw new RuntimeException('Probe returned false.');
            }

            return 'ok';
        } catch (Throwable $e) {
            logger()->warning('Health check failed', ['check' => $name, 'error' => $e->getMessage()]);

            return 'fail';
        }
    }
}
