<?php

use App\Support\Database\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Database\Fixtures;

beforeEach(fn () => Fixtures::up());
afterEach(fn () => Fixtures::down());

function postEntry(array $amounts): string
{
    return app(TenantContext::class)->run(Fixtures::B, function () use ($amounts) {
        $entry = (string) Str::uuid7();
        DB::table('fx_entries')->insert(['id' => $entry, 'organisation_id' => Fixtures::B]);
        DB::table('fx_lines')->insert(array_map(fn (int $amount) => [
            'id' => Str::uuid7(), 'organisation_id' => Fixtures::B, 'entry_id' => $entry,
            'currency' => 'USD', 'amount' => $amount, 'base_amount' => $amount * 1500,
        ], $amounts));

        return $entry;
    });
}

it('commits a balanced entry', function () {
    postEntry([100, -100]);
    expect(app(TenantContext::class)->run(Fixtures::B, fn () => DB::table('fx_lines')->count()))->toBe(2);
});

it('rejects an unbalanced entry at commit', fn () => postEntry([100]))->throws(Exception::class, 'unbalanced entry');

it('rejects edits to posted lines', function () {
    postEntry([100, -100]);
    app(TenantContext::class)->run(Fixtures::B, fn () => DB::table('fx_lines')->update(['amount' => 1]));
})->throws(QueryException::class, 'immutable');

it('rejects lines added after posting', function () {
    $entry = postEntry([100, -100]);
    app(TenantContext::class)->run(Fixtures::B, fn () => DB::table('fx_lines')->insert([
        'id' => Str::uuid7(), 'organisation_id' => Fixtures::B, 'entry_id' => $entry,
        'currency' => 'USD', 'amount' => 0, 'base_amount' => 0,
    ]));
})->throws(QueryException::class, 'already posted');

it('rejects overlapping leases on one unit', function () {
    app(TenantContext::class)->run(Fixtures::B, function () {
        foreach ([['2027-01-01', '2028-01-01'], ['2027-06-01', '2028-06-01']] as [$start, $end]) {
            DB::table('fx_leases')->insert([
                'id' => Str::uuid7(), 'organisation_id' => Fixtures::B, 'unit_id' => Fixtures::UNIT_B,
                'starts_on' => $start, 'ends_on' => $end,
            ]);
        }
    });
})->throws(QueryException::class, 'fx_leases_no_overlap');
