<?php

use App\Models\Books;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Accounting\Ledger;
use App\Support\Banking\Funds;
use App\Support\Database\TenantContext;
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
    $this->landlord = $this->postJson('/api/v1/owners', ['kind' => 'individual', 'name' => 'Oyin', 'email' => null,
        'phone' => null, 'address' => null], $this->headers)->json('data.id');
    $this->postJson("/api/v1/properties/{$this->property}/ownerships",
        ['owner_id' => $this->landlord, 'share' => '100', 'starts_on' => '2026-01-01', 'ends_on' => null], $this->headers)->assertCreated();
    // Ten per cent of rent collected, keeping 100 back.
    $this->postJson("/api/v1/properties/{$this->property}/management-agreements", ['owner_id' => $this->landlord,
        'starts_on' => '2026-01-01', 'ends_on' => null, 'fee_basis' => 'rent_collected', 'fee_rate' => '10',
        'fee_amount' => null, 'reserve_amount' => '100', 'approval_limit' => null], $this->headers)->assertCreated();
    $unit = $this->getJson("/api/v1/properties/{$this->property}", $this->headers)->json('data.units.0.id');
    $tenant = $this->postJson('/api/v1/tenants',
        ['kind' => 'individual', 'name' => 'Tola', 'email' => null, 'phone' => null, 'address' => null], $this->headers)->json('data.id');
    $lease = $this->postJson('/api/v1/leases', ['unit_id' => $unit, 'application_id' => null,
        'type' => 'residential_fixed', 'starts_on' => '2027-03-01', 'ends_on' => null, 'rent_amount' => '1000',
        'frequency' => 'monthly', 'deposit_amount' => '500', 'deposit_holder' => 'manager', 'late_fee_type' => 'none',
        'late_fee' => null, 'grace_days' => 0, 'tenant_ids' => [$tenant], 'charges' => []], $this->headers)
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/leases/{$lease}/activate", [], $this->headers)->assertOk();
    $this->postJson('/api/v1/billing-runs', ['from' => '2027-03-01', 'through' => '2027-03-01'], $this->headers)->assertOk();
    $this->postJson('/api/v1/payments', ['lease_id' => $lease, 'received_on' => '2027-03-05', 'amount' => '1500',
        'method' => 'bank_transfer', 'reference' => null], money())->assertCreated();
});

function money(): array
{
    return test()->headers + ['Idempotency-Key' => (string) Str::uuid7()];
}

function send(string $path, array $data)
{
    return test()->postJson("/api/v1/{$path}", ['books_id' => test()->books] + $data, money());
}

function accountId(string $code): string
{
    return collect(test()->getJson('/api/v1/books/'.test()->books, test()->headers)->json('data.accounts'))
        ->firstWhere('code', $code)['id'];
}

function trustDifference(string $currency = 'NGN'): int
{
    return app(TenantContext::class)->run(test()->organisation->id,
        fn () => app(Funds::class)->trust(Books::query()->findOrFail(test()->books), $currency)['difference'], userId: test()->owner->id);
}

function ledger(): array
{
    return collect(test()->getJson('/api/v1/books/'.test()->books, test()->headers)->json('data.accounts'))
        ->mapWithKeys(fn (array $a) => [$a['code'] => $a['balance']['amount']])->filter()->all();
}

it('charges a fee, pays a bill, pays the owner and still reconciles to nothing', function () {
    expect(trustDifference())->toBe(0);

    send('management-fees', ['month' => '2027-03'])->assertOk()->assertJsonPath('data.created', 1);
    send('management-fees', ['month' => '2027-03'])->assertOk()->assertJsonPath('data.created', 0);
    expect(trustDifference())->toBe(0);

    $bill = send('bills', ['property_id' => $this->property, 'account_id' => null, 'payee' => 'Plumber', 'reference' => null,
        'description' => 'Leak', 'amount' => '200', 'issued_on' => '2027-03-10', 'due_on' => '2027-03-20'])
        ->assertCreated()->assertJsonPath('data.managed', true)->json('data.id');
    $this->postJson("/api/v1/bills/{$bill}/payments", ['amount' => '201', 'date' => '2027-03-12'], money())->assertStatus(422);
    $this->postJson("/api/v1/bills/{$bill}/payments", ['amount' => '200', 'date' => '2027-03-12'], money())
        ->assertCreated()->assertJsonPath('data.status', 'paid');
    $this->postJson("/api/v1/bills/{$bill}/void", ['reason' => 'x'], $this->headers)->assertStatus(409);
    expect(trustDifference())->toBe(0);

    // Held 1000 rent less 100 fee and 200 bill; 100 stays in reserve.
    send('distributions', ['property_id' => $this->property, 'currency' => 'NGN', 'amount' => '601', 'date' => '2027-03-20'])->assertStatus(422);
    $distribution = send('distributions', ['property_id' => $this->property, 'currency' => 'NGN', 'amount' => '600', 'date' => '2027-03-20'])
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/distributions/{$distribution}/approve", [], $this->headers)->assertNoContent();
    $this->postJson("/api/v1/distributions/{$distribution}/approve", [], $this->headers)->assertStatus(409);

    send('fee-transfers', ['currency' => 'NGN', 'amount' => '101', 'date' => '2027-03-20'])->assertStatus(422);
    send('fee-transfers', ['currency' => 'NGN', 'amount' => '100', 'date' => '2027-03-20'])->assertCreated();

    expect(trustDifference())->toBe(0)
        // Trust holds the deposit and the reserve. The fee is now in the company's bank.
        ->and(ledger())->toBe(['1000' => 60000, '1010' => 10000, '2200' => -10000, '2210' => -50000, '4100' => -10000]);

    $this->getJson('/api/v1/owner-statement?'.http_build_query(['books_id' => $this->books, 'owner_id' => $this->landlord,
        'from' => '2027-03-01', 'to' => '2027-03-31']), $this->headers)->assertOk()
        ->assertJsonPath('data.0.closing.amount', 10000)->assertJsonPath('data.0.paid_to_owner.amount', 60000);
});

it('makes a second person approve a distribution when the company asks for that', function () {
    $this->patchJson("/api/v1/books/{$this->books}", ['fiscal_year_start_month' => 1, 'rounding' => 'half_up',
        'journal_prefix' => 'JE', 'two_person_distributions' => true], $this->headers)->assertOk();
    $id = send('distributions', ['property_id' => $this->property, 'currency' => 'NGN', 'amount' => '100', 'date' => '2027-03-20'])
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/distributions/{$id}/approve", [], $this->headers)->assertStatus(403);
});

it('will not pay a bill with money the owner does not have', function () {
    $bill = send('bills', ['property_id' => $this->property, 'account_id' => null, 'payee' => 'Roofer', 'reference' => null,
        'description' => 'Roof', 'amount' => '5000', 'issued_on' => '2027-03-10', 'due_on' => '2027-03-20'])->json('data.id');
    $this->postJson("/api/v1/bills/{$bill}/payments", ['amount' => '5000', 'date' => '2027-03-12'], money())->assertStatus(409);
    expect(trustDifference())->toBe(0);
});

it('shows a difference when trust money moves outside the records', function () {
    send("books/{$this->books}/journal-entries", ['date' => '2027-03-20', 'description' => 'Taken', 'currency' => 'NGN', 'lines' => [
        ['account_id' => accountId('3000'), 'side' => 'debit', 'amount' => '50', 'property_id' => null],
        ['account_id' => accountId('1000'), 'side' => 'credit', 'amount' => '50', 'property_id' => null],
    ]])->assertCreated();
    expect(trustDifference())->toBe(-5000);
});

it('reconciles a bank statement only when every line matches and the balance agrees', function () {
    $create = fn (string $closing, string $lines) => send('bank-statements', ['account_id' => accountId('1000'), 'currency' => 'NGN',
        'date' => '2027-03-20', 'closing_balance' => $closing, 'lines' => $lines])->assertCreated()->json('data.id');

    $short = $create('1490', "2027-03-05,1500,Rent\n2027-03-06,-10,Bank charge");
    $this->getJson("/api/v1/bank-statements/{$short}", $this->headers)->assertJsonPath('data.lines.0.matched', true)
        ->assertJsonPath('data.lines.1.matched', false);
    $this->postJson("/api/v1/bank-statements/{$short}/complete", [], $this->headers)->assertStatus(409);

    $other = $create('1500', '2027-03-05,1500,Rent');
    // The first statement already claimed the receipt.
    $this->getJson("/api/v1/bank-statements/{$other}", $this->headers)->assertJsonPath('data.lines.0.matched', false);
    $line = fn (string $statement) => $this->getJson("/api/v1/bank-statements/{$statement}", $this->headers)->json('data.lines.0.id');
    $this->putJson("/api/v1/bank-statements/{$short}/lines/{$line($short)}", ['journal_line_id' => null], $this->headers)->assertNoContent();
    $open = $this->getJson("/api/v1/bank-statements/{$other}", $this->headers)->json('data.unmatched.0.id');
    $this->putJson("/api/v1/bank-statements/{$other}/lines/{$line($other)}", ['journal_line_id' => $open], $this->headers)->assertNoContent();
    $this->postJson("/api/v1/bank-statements/{$other}/complete", [], $this->headers)->assertNoContent();
});

it('records a provider payout and its fee without disturbing client money', function () {
    // Online money normally arrives by webhook; a journal stands in for it here.
    app(TenantContext::class)->run($this->organisation->id, function () {
        $books = Books::query()->findOrFail($this->books);
        $funds = app(Funds::class);
        $line = fn (string $role, int $amount) => ['account_id' => (string) $funds->accounts($books, $role)->value('account_id'), 'amount' => $amount];
        app(Ledger::class)->post($books, '2027-03-10', 'Online rent', [
            $line('gateway_clearing', 20000), $line('tenant_credit', -20000),
        ], ['type' => 'test', 'id' => (string) Str::uuid7(), 'event' => 'managed.gateway_received'], $this->owner->id);
    }, userId: $this->owner->id);
    expect(trustDifference())->toBe(0);

    send('payouts', ['provider' => 'paystack', 'client_money' => true, 'currency' => 'NGN', 'amount' => '197', 'fee' => '3',
        'fee_bearer' => 'company', 'property_id' => null, 'date' => '2027-03-12'])->assertCreated();

    expect(trustDifference())->toBe(0)
        ->and(ledger()['1000'])->toBe(170000)->and(ledger()['1010'])->toBe(-300)->and(ledger()['5100'])->toBe(300);
});

it('revalues open foreign money and reverses it the next day', function () {
    $usd = fn (string $type, string $rate, string $date) => $this->postJson('/api/v1/exchange-rates', ['from_currency' => 'USD',
        'to_currency' => 'NGN', 'rate_date' => $date, 'type' => $type, 'rate' => $rate, 'source' => 'test'], $this->headers)->assertCreated();
    $usd('spot', '1500', '2027-03-01');
    $usd('closing', '1600', '2027-03-15');
    send("books/{$this->books}/journal-entries", ['date' => '2027-03-02', 'description' => 'Dollars', 'currency' => 'USD', 'lines' => [
        ['account_id' => accountId('1010'), 'side' => 'debit', 'amount' => '10', 'property_id' => null],
        ['account_id' => accountId('3000'), 'side' => 'credit', 'amount' => '10', 'property_id' => null],
    ]])->assertCreated();

    send('revaluations', ['as_of' => '2027-03-15'])->assertCreated()->assertJsonPath('data.lines', 2);
    send('revaluations', ['as_of' => '2027-03-15'])->assertStatus(409);
    // Gain and its reversal, a day apart, leave nothing behind.
    expect(ledger()['4900'] ?? 0)->toBe(0);
});
