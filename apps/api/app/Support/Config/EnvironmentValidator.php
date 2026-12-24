<?php

namespace App\Support\Config;

/** Checks settings at start-up so a bad deployment stops with a clear message. */
final class EnvironmentValidator
{
    private const REQUIRED = [
        'app.key' => 'APP_KEY',
        'database.connections.pgsql.host' => 'DB_HOST',
        'database.connections.pgsql.database' => 'DB_DATABASE',
        'database.connections.pgsql.username' => 'DB_USERNAME',
        'database.connections.pgsql.password' => 'DB_PASSWORD',
        'database.redis.default.host' => 'REDIS_HOST',
        'filesystems.disks.s3.bucket' => 'AWS_BUCKET',
        'filesystems.disks.s3.key' => 'AWS_ACCESS_KEY_ID',
        'filesystems.disks.s3.secret' => 'AWS_SECRET_ACCESS_KEY',
    ];

    /**
     * @param  array<string, mixed>  $config  Values keyed by configuration path.
     * @return list<string>
     */
    public function problems(array $config, string $environment): array
    {
        $problems = [];

        foreach (self::REQUIRED as $key => $variable) {
            if (blank($config[$key] ?? null)) {
                $problems[] = "{$variable} is required.";
            }
        }

        if (($config['database.connections.pgsql.username'] ?? null) === 'pms_migrator'
            || ($config['database.connections.pgsql.username'] ?? null) === 'pms_platform') {
            $problems[] = 'DB_USERNAME must be the restricted application role.';
        }

        if ($environment === 'production') {
            if ($config['app.debug'] ?? false) {
                $problems[] = 'APP_DEBUG must be false in production.';
            }
            foreach (['database.connections.pgsql.password' => 'DB_PASSWORD', 'filesystems.disks.s3.secret' => 'AWS_SECRET_ACCESS_KEY'] as $key => $variable) {
                if (str_starts_with((string) ($config[$key] ?? ''), 'local-only')) {
                    $problems[] = "{$variable} still has its local development value.";
                }
            }
        }

        return $problems;
    }

    /** @return array<string, mixed> */
    public function current(): array
    {
        $keys = [...array_keys(self::REQUIRED), 'app.debug'];

        return array_combine($keys, array_map(fn (string $key) => config($key), $keys));
    }
}
