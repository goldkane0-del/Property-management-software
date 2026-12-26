<?php

use App\Support\Database\CatalogueCheck;
use Illuminate\Support\Facades\DB;
use Tests\Database\Fixtures;

afterEach(fn () => Fixtures::down());

function catalogueProblems(): array
{
    return app(CatalogueCheck::class)->run(DB::connection('migrator'), config('tenancy.global_tables'), 'pms_app', config('tenancy.read_policies'));
}

it('passes the real schema', fn () => expect(catalogueProblems())->toBe([]));

it('passes tables made with the tenant helper', function () {
    Fixtures::up();
    expect(catalogueProblems())->toBe([]);
});

it('fails a deliberately unprotected table', function () {
    DB::connection('migrator')->statement('create table fx_unprotected (id int, organisation_id uuid not null)');

    expect(implode("\n", catalogueProblems()))->toContain('fx_unprotected: row level security');
});

it('fails a table with an extra permissive policy', function () {
    Fixtures::up();
    DB::connection('migrator')->statement('create policy leak on fx_units using (true)');

    expect(implode("\n", catalogueProblems()))->toContain('fx_units: must have exactly');
});

it('fails a privileged application role', function () {
    expect(implode("\n", app(CatalogueCheck::class)->run(DB::connection('migrator'), config('tenancy.global_tables'), 'pms_platform')))
        ->toContain('must not be a superuser');
});
