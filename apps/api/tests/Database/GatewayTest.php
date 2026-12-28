<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
use App\Support\Gateways\Paystack;
use App\Support\Gateways\Stripe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// The providers are simulated here. Nothing in this suite calls Stripe or Paystack.
beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->travelTo('2027-03-20 12:00:00');
    config(['services.stripe.secret' => 'sk_test_local', 'services.stripe.webhook_secret' => 'whsec_local_only']);
    Http::preventStrayRequests();
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $this->entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
    $this->books = $this->postJson('/api/v1/books', ['legal_entity_id' => $this->entity], $this->headers)->json('data.id');
});

function leaseIn(?string $currency = null): string
{
    $headers = test()->headers;
    $property = test()->postJson('/api/v1/properties', ['legal_entity_id' => test()->entity, 'name' => 'House '.Str::random(6),
        'type' => 'single_family', 'branch_id' => null, 'address_line' => '1 Road', 'city' => 'Ikeja', 'region' => null,
        'country' => 'NG', 'postal_code' => null, 'description' => null]
        + ($currency === null ? [] : ['currency' => $currency]), $headers)->json('data.id');
    $unit = test()->getJson("/api/v1/properties/{$property}", $headers)->json('data.units.0.id');
    $tenant = test()->postJson('/api/v1/tenants',
        ['kind' => 'individual', 'name' => 'Tola', 'email' => null, 'phone' => null, 'address' => null], $headers)->json('data.id');
    $lease = test()->postJson('/api/v1/leases', ['unit_id' => $unit, 'application_id' => null,
        'type' => 'residential_fixed', 'starts_on' => '2027-03-01', 'ends_on' => null, 'rent_amount' => '100',
        'frequency' => 'monthly', 'deposit_amount' => '0', 'deposit_holder' => 'manager', 'late_fee_type' => 'none',
        'late_fee' => null, 'grace_days' => 0, 'tenant_ids' => [$tenant], 'charges' => []], $headers)->assertCreated()->json('data.id');
    test()->postJson("/api/v1/leases/{$lease}/activate", [], $headers)->assertOk();

    return $lease;
}

function spot(string $date, string $rate): void
{
    test()->postJson('/api/v1/exchange-rates', ['from_currency' => 'USD', 'to_currency' => 'NGN', 'rate_date' => $date,
        'type' => 'spot', 'rate' => $rate, 'source' => 'test'], test()->headers)->assertCreated();
}

function bill(): void
{
    test()->postJson('/api/v1/billing-runs', ['from' => '2027-03-01', 'through' => '2027-03-01'], test()->headers)->assertOk();
}

function paystack(): string
{
    Http::fake(['api.paystack.co/transaction?*' => Http::response(['status' => true])]);

    return test()->postJson('/api/v1/gateway-accounts', ['books_id' => test()->books, 'provider' => 'paystack',
        'secret_key' => 'sk_test_localonly', 'signing_secret' => 'whsec_localonly'], test()->headers)
        ->assertCreated()->json('data.id');
}

/** A link for a lease, with the provider's replies simulated. */
function payLink(string $lease, string $account, int $paid, string $currency = 'NGN')
{
    Http::fake([
        'api.paystack.co/transaction/initialize' => fn ($request) => Http::response(['data' => [
            'reference' => $request['reference'], 'authorization_url' => 'https://checkout.example.test/x']]),
        'api.paystack.co/transaction/verify/*' => Http::response(['data' => [
            'status' => 'success', 'amount' => $paid, 'currency' => $currency]]),
    ]);

    return test()->postJson('/api/v1/checkouts', ['lease_id' => $lease, 'gateway_account_id' => $account,
        'amount' => '100', 'email' => 'tola@example.test'], test()->headers + ['Idempotency-Key' => (string) Str::uuid7()]);
}

function notify(string $account, string $reference, ?string $secret = 'whsec_localonly')
{
    $body = (string) json_encode(['event' => 'charge.success', 'data' => ['id' => 42, 'reference' => $reference]]);
    $time = now()->getTimestamp();
    $signature = "t={$time},v1=whk_test:".hash_hmac('sha512', "{$time}.{$body}", (string) $secret);

    return test()->call('POST', "/api/v1/webhooks/paystack/{$account}", server: ['HTTP_PAYSTACK_SIGNATURE' => $signature,
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body);
}

function balances(): array
{
    return collect(test()->getJson('/api/v1/books/'.test()->books, test()->headers)->json('data.accounts'))
        ->mapWithKeys(fn (array $a) => [$a['code'] => $a['balance']['amount']])->filter()->all();
}

function scoped(Closure $work): mixed
{
    return app(TenantContext::class)->run(test()->organisation->id, $work, userId: test()->owner->id);
}

it('never returns or stores a provider key in the clear', function () {
    paystack();
    $response = $this->getJson('/api/v1/gateway-accounts', $this->headers)->assertOk()
        ->assertJsonPath('data.0.mode', 'test')->assertJsonPath('data.0.ready', true);

    expect($response->getContent())->not->toContain('localonly')
        ->and(scoped(fn () => DB::table('gateway_accounts')->value('secret_key')))->not->toContain('localonly');
});

it('records a paid link once, after confirming it with the provider', function () {
    $lease = leaseIn();
    bill();
    $account = paystack();
    $checkout = payLink($lease, $account, 10000)->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');

    notify($account, $checkout, 'whsec_wrong')->assertStatus(401);
    expect(scoped(fn () => DB::table('payments')->count()))->toBe(0);

    notify($account, $checkout)->assertOk();
    notify($account, $checkout)->assertOk();

    expect(scoped(fn () => DB::table('payments')->pluck('method')->all()))->toBe(['paystack'])
        // Waits in gateway clearing until the provider pays it out.
        ->and(balances())->toBe(['1050' => 10000, '4000' => -10000]);
});

it('holds back a payment whose amount differs from the link', function () {
    $lease = leaseIn();
    $account = paystack();
    $checkout = payLink($lease, $account, 500)->json('data.id');

    $this->postJson("/api/v1/checkouts/{$checkout}/check", [], $this->headers)->assertOk()->assertJsonPath('data.status', 'review');
    expect(scoped(fn () => DB::table('payments')->count()))->toBe(0);
});

it('creates the Stripe account itself and accepts only a signed notification', function () {
    Http::fake([
        'api.stripe.com/v1/accounts' => Http::response(['id' => 'acct_1']),
        'api.stripe.com/v1/account_links' => Http::response(['url' => 'https://connect.example.test/on']),
    ]);
    $this->postJson('/api/v1/gateway-accounts', ['books_id' => $this->books, 'provider' => 'stripe'], $this->headers)
        ->assertCreated()->assertJsonPath('data.onboarding_url', 'https://connect.example.test/on');
    $send = function (string $secret) {
        $body = (string) json_encode(['id' => 'evt_1', 'type' => 'account.updated', 'account' => 'acct_1',
            'data' => ['object' => ['charges_enabled' => true]]]);
        $time = now()->getTimestamp();

        return $this->call('POST', '/api/v1/webhooks/stripe', server: ['CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret)], content: $body);
    };

    $send('whsec_wrong')->assertStatus(401);
    $this->getJson('/api/v1/gateway-accounts', $this->headers)->assertJsonPath('data.0.ready', false);
    $send('whsec_local_only')->assertOk();
    $this->getJson('/api/v1/gateway-accounts', $this->headers)->assertJsonPath('data.0.ready', true);
});

it('refuses old or altered signatures', function () {
    $now = 1_800_000_000;
    $sign = fn (int $time) => "t={$time},v1=".hash_hmac('sha256', "{$time}.body", 's');
    $older = hash_hmac('sha512', 'body', 'key');

    expect(Stripe::signed('body', $sign($now), 's', $now))->toBeTrue()
        ->and(Stripe::signed('body', $sign($now - 301), 's', $now))->toBeFalse()
        ->and(Stripe::signed('other', $sign($now), 's', $now))->toBeFalse()
        ->and(Paystack::signed('body', null, $older, null, 'key', $now))->toBeTrue()
        ->and(Paystack::signed('other', null, $older, null, 'key', $now))->toBeFalse()
        ->and(Paystack::signed('body', null, null, null, 'key', $now))->toBeFalse();
});

it('books the exchange gain or loss when a foreign invoice is paid at another rate', function () {
    spot('2027-03-01', '1500');
    $lease = leaseIn('USD');
    bill();
    // 100 USD raised at 1500, paid in two parts at 1600.
    spot('2027-03-15', '1600');
    foreach (['40', '60'] as $amount) {
        $this->postJson('/api/v1/payments', ['lease_id' => $lease, 'received_on' => '2027-03-20', 'amount' => $amount,
            'method' => 'bank_transfer', 'reference' => null], $this->headers + ['Idempotency-Key' => (string) Str::uuid7()])
            ->assertCreated();
    }

    // Bank 160,000 NGN, rent 150,000 NGN, gain 10,000 NGN, nothing left owing or in credit.
    expect(balances())->toBe(['1010' => 16000000, '4000' => -15000000, '4900' => -1000000]);
});

it('says why a foreign lease was not billed when there is no rate', function () {
    leaseIn('USD');
    $this->postJson('/api/v1/billing-runs', ['from' => '2027-03-01', 'through' => '2027-03-01'], $this->headers)
        ->assertOk()->assertJsonPath('data.created', 0)->assertJsonCount(1, 'data.skipped');
});
