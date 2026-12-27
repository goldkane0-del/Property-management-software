<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->travelTo('2027-03-20 12:00:00');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
    $this->books = $this->postJson('/api/v1/books', ['legal_entity_id' => $entity], $this->headers)->json('data.id');
    $this->property = $this->postJson('/api/v1/properties', ['legal_entity_id' => $entity, 'name' => 'House',
        'type' => 'single_family', 'branch_id' => null, 'address_line' => '1 Road', 'city' => 'Ikeja', 'region' => null,
        'country' => 'NG', 'postal_code' => null, 'description' => null], $this->headers)->json('data.id');
    $unit = $this->getJson("/api/v1/properties/{$this->property}", $this->headers)->json('data.units.0.id');
    $tenant = $this->postJson('/api/v1/tenants',
        ['kind' => 'individual', 'name' => 'Tola', 'email' => null, 'phone' => null, 'address' => null], $this->headers)->json('data.id');
    $this->lease = $this->postJson('/api/v1/leases', ['unit_id' => $unit, 'application_id' => null,
        'type' => 'residential_fixed', 'starts_on' => '2027-01-01', 'ends_on' => null, 'rent_amount' => '1000',
        'frequency' => 'monthly', 'deposit_amount' => '2000', 'deposit_holder' => 'manager', 'late_fee_type' => 'none',
        'late_fee' => null, 'grace_days' => 0, 'tenant_ids' => [$tenant], 'charges' => []], $this->headers)
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/leases/{$this->lease}/activate", [], $this->headers)->assertOk();
});

/** Gives the property an owner, so rent is held for them. */
function withOwner(): void
{
    $owner = test()->postJson('/api/v1/owners', ['kind' => 'individual', 'name' => 'Oyin', 'email' => null,
        'phone' => null, 'address' => null], test()->headers)->json('data.id');
    test()->postJson('/api/v1/properties/'.test()->property.'/ownerships',
        ['owner_id' => $owner, 'share' => '100', 'starts_on' => '2026-01-01', 'ends_on' => null], test()->headers)->assertCreated();
}

function billRun(string $from = '2027-01-01', string $through = '2027-03-20')
{
    return test()->postJson('/api/v1/billing-runs', ['from' => $from, 'through' => $through], test()->headers);
}

function pay(string $amount, ?string $key = null, string $date = '2027-03-20')
{
    return test()->postJson('/api/v1/payments', ['lease_id' => test()->lease, 'received_on' => $date, 'amount' => $amount,
        'method' => 'bank_transfer', 'reference' => null], test()->headers + ['Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function keyed(): array
{
    return test()->headers + ['Idempotency-Key' => (string) Str::uuid7()];
}

/** Account code => balance in minor units, debits positive, from the trial balance. */
function trial(): array
{
    $accounts = test()->getJson('/api/v1/books/'.test()->books, test()->headers)->json('data.accounts');

    return collect($accounts)->mapWithKeys(fn (array $a) => [$a['code'] => $a['balance']['amount']])
        ->filter(fn (int $amount) => $amount !== 0)->all();
}

function figures(): array
{
    return collect(test()->getJson('/api/v1/leases/'.test()->lease.'/balance', test()->headers)->json('data'))
        ->map(fn (array $money) => $money['amount'])->all();
}

it('bills each period and the deposit once', function () {
    billRun()->assertOk()->assertJsonPath('data.created', 4);
    billRun()->assertOk()->assertJsonPath('data.created', 0);

    expect(figures())->toBe(['outstanding' => 500000, 'credit' => 0, 'deposit_held' => 0])
        // Company-owned: rent is income when invoiced.
        ->and(trial())->toBe(['1200' => 500000, '2100' => -200000, '4000' => -300000]);
});

it('pays the oldest invoices first, keeps the rest as credit and uses it on the next bill', function () {
    billRun();
    $key = (string) Str::uuid7();
    pay('5500', $key)->assertCreated()->assertJsonPath('data.number', 'RCT-000001')->assertJsonPath('data.unused.amount', 50000);
    pay('5500', $key)->assertOk()->assertJsonPath('data.number', 'RCT-000001');
    pay('1', $key)->assertStatus(409);
    expect(figures())->toBe(['outstanding' => 0, 'credit' => 50000, 'deposit_held' => 200000]);

    billRun('2027-04-01', '2027-04-01')->assertJsonPath('data.created', 1);
    expect(figures())->toBe(['outstanding' => 50000, 'credit' => 0, 'deposit_held' => 200000])
        ->and(trial())->toBe(['1010' => 550000, '1200' => 50000, '2210' => -200000, '4000' => -400000]);
});

it('holds rent for an owner and makes it available only when paid', function () {
    withOwner();
    billRun();
    expect(trial())->toBe(['1200' => 500000, '2100' => -200000, '2110' => -300000]);

    // January and the deposit fall due on the same day, ahead of February.
    pay('3000')->assertCreated();
    expect(trial())->toBe(['1000' => 300000, '1200' => 200000, '2110' => -200000, '2200' => -100000, '2210' => -200000]);
});

it('takes back an invoice by credit note and never more than is owed', function () {
    billRun('2027-03-01', '2027-03-01');
    $invoice = $this->getJson('/api/v1/invoices', $this->headers)->json('data.0.id');
    $credit = fn (string $amount) => $this->postJson("/api/v1/invoices/{$invoice}/credit-notes",
        ['amount' => $amount, 'date' => '2027-03-20', 'reason' => 'Goodwill'], $this->headers);

    $credit('1001')->assertStatus(422);
    $credit('1000')->assertCreated();
    $this->getJson('/api/v1/invoices', $this->headers)->assertJsonPath('data.0.status', 'settled');
    expect(trial())->toBe([]);
});

it('reverses a bounced payment so the invoices are owed again', function () {
    withOwner();
    billRun();
    $id = pay('5500')->json('data.id');
    $this->postJson("/api/v1/payments/{$id}/reverse", ['date' => '2027-03-20', 'reason' => 'Bounced'], $this->headers)->assertCreated();
    $this->postJson("/api/v1/payments/{$id}/reverse", ['date' => '2027-03-20', 'reason' => 'Again'], $this->headers)->assertStatus(409);

    expect(figures())->toBe(['outstanding' => 500000, 'credit' => 0, 'deposit_held' => 0])
        ->and(trial())->toBe(['1200' => 500000, '2100' => -200000, '2110' => -300000]);
});

it('refunds only unused money and returns only the deposit held', function () {
    billRun();
    $id = pay('5500')->json('data.id');
    $refund = fn (string $amount) => $this->postJson("/api/v1/payments/{$id}/refunds",
        ['amount' => $amount, 'date' => '2027-03-20', 'reason' => 'Overpaid'], keyed());
    $return = fn (string $amount) => $this->postJson("/api/v1/leases/{$this->lease}/deposit-returns",
        ['amount' => $amount, 'date' => '2027-03-20', 'reason' => 'Moved out'], keyed());

    $refund('501')->assertStatus(422);
    $refund('500')->assertCreated();
    $return('2001')->assertStatus(422);
    $return('2000')->assertCreated();
    // A payment with money given back cannot then be undone.
    $this->postJson("/api/v1/payments/{$id}/reverse", ['date' => '2027-03-20', 'reason' => 'x'], $this->headers)->assertStatus(409);
    expect(figures())->toBe(['outstanding' => 0, 'credit' => 0, 'deposit_held' => 0])
        ->and(trial())->toBe(['1010' => 300000, '4000' => -300000]);
});

it('charges one late fee for each overdue rent invoice', function () {
    DB::connection('migrator')->transaction(function () {
        DB::connection('migrator')->select("select set_config('app.org_id', ?, true)", [$this->organisation->id]);
        DB::connection('migrator')->table('leases')->where('id', $this->lease)
            ->update(['late_fee_type' => 'percent', 'late_fee_bps' => 500, 'grace_days' => 7]);
    });
    billRun()->assertJsonPath('data.created', 7);
    billRun()->assertJsonPath('data.created', 0);
    expect(figures()['outstanding'])->toBe(515000);
});

it('refuses in the database to spend a payment twice', function () {
    billRun();
    pay('500');
    $run = fn () => app(TenantContext::class)->run($this->organisation->id, function () {
        $row = (array) DB::table('payment_allocations')->first();
        DB::table('payment_allocations')->insert(['id' => (string) Str::uuid7()] + $row);
    }, userId: $this->owner->id);

    expect($run)->toThrow(QueryException::class)
        ->and(fn () => app(TenantContext::class)->run($this->organisation->id,
            fn () => DB::table('invoices')->update(['amount' => 1]), userId: $this->owner->id))->toThrow(QueryException::class);
});

it('keeps system entries from being reversed in the journal', function () {
    billRun('2027-03-01', '2027-03-01');
    $entry = $this->getJson("/api/v1/books/{$this->books}/journal-entries", $this->headers)->json('data.0.id');

    $this->postJson("/api/v1/books/{$this->books}/journal-entries/{$entry}/reverse",
        ['date' => '2027-03-20', 'reason' => 'x'], $this->headers)->assertStatus(409);
});

it('shows billing only to those allowed and within their properties', function () {
    billRun();
    [$manager] = staffMember($this, 'property_manager');
    $this->actingAs($manager);
    // Nothing is assigned to them yet.
    $this->getJson('/api/v1/invoices', $this->headers)->assertOk()->assertJsonPath('total', 0);
    pay('10')->assertNotFound();

    [$maintenance] = staffMember($this, 'maintenance_staff');
    $this->actingAs($maintenance);
    $this->getJson('/api/v1/invoices', $this->headers)->assertForbidden();
});
