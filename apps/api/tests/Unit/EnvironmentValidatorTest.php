<?php

use App\Support\Config\EnvironmentValidator;

function settings(array $overrides = []): array
{
    return array_merge([
        'app.key' => 'k', 'app.debug' => false,
        'database.connections.pgsql.host' => 'h', 'database.connections.pgsql.database' => 'd',
        'database.connections.pgsql.username' => 'pms_app', 'database.connections.pgsql.password' => 's',
        'database.redis.default.host' => 'r', 'filesystems.disks.s3.bucket' => 'b',
        'filesystems.disks.s3.key' => 'k', 'filesystems.disks.s3.secret' => 's',
    ], $overrides);
}

it('accepts complete settings', fn () => expect((new EnvironmentValidator)->problems(settings(), 'production'))->toBe([]));

it('names the missing variable', function () {
    expect((new EnvironmentValidator)->problems(settings(['app.key' => '']), 'local'))->toBe(['APP_KEY is required.']);
});

it('refuses privileged database users for the application', function () {
    expect((new EnvironmentValidator)->problems(settings(['database.connections.pgsql.username' => 'pms_platform']), 'local'))
        ->toHaveCount(1);
});

it('refuses debug mode and development secrets in production', function () {
    $problems = (new EnvironmentValidator)->problems(
        settings(['app.debug' => true, 'database.connections.pgsql.password' => 'local-only-app']),
        'production',
    );
    expect($problems)->toHaveCount(2);
});
