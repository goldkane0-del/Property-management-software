<?php

use App\Support\Database\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Database\Fixtures;

beforeEach(fn () => Fixtures::up());
afterEach(fn () => Fixtures::down());

function asOrg(string $org, Closure $work): mixed
{
    return app(TenantContext::class)->run($org, $work);
}

it('shows nothing without an organisation', fn () => expect(DB::table('fx_units')->count())->toBe(0));

it('shows an organisation only its own rows', function () {
    expect(asOrg(Fixtures::A, fn () => DB::table('fx_units')->count()))->toBe(0)
        ->and(asOrg(Fixtures::B, fn () => DB::table('fx_units')->count()))->toBe(1);
});

it('does not let one organisation update or delete another\'s rows', function () {
    expect(asOrg(Fixtures::A, fn () => DB::table('fx_units')->update(['number' => 'x'])))->toBe(0)
        ->and(asOrg(Fixtures::A, fn () => DB::table('fx_units')->delete()))->toBe(0);
});

it('rejects a write made in another organisation\'s name', function () {
    asOrg(Fixtures::A, fn () => DB::table('fx_units')->insert([
        'id' => Str::uuid7(), 'organisation_id' => Fixtures::B, 'number' => 'x',
    ]));
})->throws(QueryException::class, 'row-level security');

it('forgets the organisation when the pooled transaction ends', function () {
    asOrg(Fixtures::B, fn () => null);

    expect(DB::table('fx_units')->count())->toBe(0);
});

it('rejects a reference to another organisation\'s record', function () {
    asOrg(Fixtures::A, fn () => DB::table('fx_leases')->insert([
        'id' => Str::uuid7(), 'organisation_id' => Fixtures::A, 'unit_id' => Fixtures::UNIT_B,
        'starts_on' => '2027-01-01', 'ends_on' => '2028-01-01',
    ]));
})->throws(QueryException::class, 'foreign key');

it('refuses a second context and a malformed ID', function () {
    expect(fn () => asOrg(Fixtures::A, fn () => asOrg(Fixtures::B, fn () => null)))->toThrow(LogicException::class)
        ->and(fn () => asOrg("' or 1=1", fn () => null))->toThrow(InvalidArgumentException::class);
});

it('gives the application role no way around row security', function () {
    $role = DB::selectOne('select current_user as name, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

    expect($role->name)->toBe('pms_app')->and($role->rolsuper)->toBeFalse()->and($role->rolbypassrls)->toBeFalse();
    expect(fn () => DB::statement('alter table fx_units disable row level security'))->toThrow(QueryException::class);
    expect(fn () => DB::table('migrations')->delete())->toThrow(QueryException::class, 'permission denied');
});

it('lets only the platform role read across organisations', function () {
    expect(DB::connection('platform')->table('fx_units')->count())->toBe(1);
});
