<?php

use App\Models\Books;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Accounting\Chart;
use App\Support\Accounting\Ledger;
use App\Support\Accounting\TaxCalculator;
use App\Support\Database\TenantContext;
use App\Support\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $this->entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
    $this->books = $this->postJson('/api/v1/books', ['legal_entity_id' => $this->entity], $this->headers)
        ->assertCreated()->json('data.id');
    $this->accounts = collect($this->getJson("/api/v1/books/{$this->books}", $this->headers)->json('data.accounts'))
        ->keyBy('code');
});

function journal(string $date, string $debit, string $credit, ?string $key = null, string $currency = 'NGN')
{
    $accounts = test()->accounts;

    return test()->postJson('/api/v1/books/'.test()->books.'/journal-entries', [
        'date' => $date, 'description' => 'Test', 'currency' => $currency, 'lines' => [
            ['account_id' => $accounts['1010']['id'], 'side' => 'debit', 'amount' => $debit, 'property_id' => null],
            ['account_id' => $accounts['3000']['id'], 'side' => 'credit', 'amount' => $credit, 'property_id' => null],
        ],
    ], test()->headers + ['Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function inCompany(Closure $work): mixed
{
    return app(TenantContext::class)->run(test()->organisation->id, $work, userId: test()->owner->id);
}

/** Row security hides the ledger from a connection with no company chosen. */
function entryCount(): int
{
    return inCompany(fn () => DB::table('journal_entries')->count());
}

function balance(): int
{
    return inCompany(fn () => (int) DB::table('journal_lines')->sum('base_amount'));
}

it('posts a balanced journal once, however often it is sent', function () {
    $key = (string) Str::uuid7();
    journal('2027-01-10', '500', '500', $key)->assertCreated()->assertJsonPath('data.number', 'JE-000001');
    journal('2027-01-10', '500', '500', $key)->assertOk()->assertJsonPath('data.number', 'JE-000001');
    journal('2027-01-10', '600', '600', $key)->assertStatus(409);
    journal('2027-01-10', '500', '499')->assertStatus(422);

    expect(entryCount())->toBe(1)->and(balance())->toBe(0);
});

it('refuses in the database what the application would never send', function () {
    journal('2027-01-10', '500', '500')->assertCreated();
    $entry = inCompany(fn () => DB::table('journal_entries')->first());
    $line = inCompany(fn () => DB::table('journal_lines')->first());
    $copy = fn (array $changes) => array_merge((array) $line, ['id' => (string) Str::uuid7()], $changes);

    // Posted rows cannot be changed, removed or added to.
    expect(fn () => inCompany(fn () => DB::table('journal_lines')->update(['amount' => 1])))->toThrow(QueryException::class)
        ->and(fn () => inCompany(fn () => DB::table('journal_entries')->delete()))->toThrow(QueryException::class)
        ->and(fn () => inCompany(fn () => DB::table('journal_lines')->insert($copy([]))))->toThrow(QueryException::class);
    // An entry that does not balance cannot commit.
    expect(fn () => inCompany(function () use ($entry, $copy) {
        $id = (string) Str::uuid7();
        DB::table('journal_entries')->insert(array_merge(collect((array) $entry)->except('txid')->all(),
            ['id' => $id, 'number' => 99, 'source_id' => $id]));
        DB::table('journal_lines')->insert($copy(['entry_id' => $id]));
        DB::table('journal_lines')->insert($copy(['entry_id' => $id]));
    }))->toThrow(Exception::class);

    expect(entryCount())->toBe(1)->and(balance())->toBe(0);
});

it('corrects by reversal, once, and keeps the original', function () {
    $id = journal('2027-01-10', '500', '500')->json('data.id');
    $reverse = fn (string $date) => $this->postJson("/api/v1/books/{$this->books}/journal-entries/{$id}/reverse",
        ['date' => $date, 'reason' => 'Wrong account'], $this->headers);

    $reverse('2027-01-09')->assertStatus(422);
    $reverse('2027-01-11')->assertCreated()->assertJsonPath('data.reversal_of', $id);
    $reverse('2027-01-12')->assertStatus(409);
    $this->getJson("/api/v1/books/{$this->books}", $this->headers)->assertJsonPath('data.accounts.1.balance.amount', 0);
});

it('rejects postings into a closed period', function () {
    $url = "/api/v1/books/{$this->books}/periods";
    $this->postJson($url, ['year' => 2027], $this->headers)->assertCreated();
    $this->postJson($url, ['year' => 2027], $this->headers)->assertStatus(409);
    $january = collect($this->getJson($url, $this->headers)->json('data'))->firstWhere('starts_on', '2027-01-01');
    $this->patchJson("{$url}/{$january['id']}", ['status' => 'closed'], $this->headers)->assertNoContent();

    journal('2027-01-31', '1', '1')->assertStatus(422)->assertJsonValidationErrors('date');
    journal('2027-02-01', '1', '1')->assertCreated();
});

it('converts foreign amounts at the stored rate and still balances in base currency', function () {
    journal('2027-03-01', '10.00', '10.00', currency: 'USD')->assertStatus(422)->assertJsonValidationErrors('currency');
    $this->postJson('/api/v1/exchange-rates', ['from_currency' => 'USD', 'to_currency' => 'NGN', 'rate_date' => '2026-03-01',
        'type' => 'spot', 'rate' => '1500.333', 'source' => 'manual'], $this->headers)->assertCreated();

    journal('2027-03-01', '10.00', '10.00', currency: 'USD')->assertCreated()
        ->assertJsonPath('data.lines.0.base', ['amount' => 1500333, 'currency' => 'NGN']);
    expect(balance())->toBe(0);
});

it('posts every built-in rule from the chart, balanced', function () {
    inCompany(function () {
        $books = Books::query()->findOrFail($this->books);
        foreach (array_keys(Chart::RULES) as $i => $event) {
            app(Ledger::class)->postEvent($books, $event, 1000 + $i, 'NGN', '2027-01-01', $event, [], 'test', (string) Str::uuid7(), $this->owner->id);
        }
    });

    expect(entryCount())->toBe(count(Chart::RULES))->and(balance())->toBe(0);
});

it('stays balanced through a random run of postings and reversals', function () {
    mt_srand(2027);
    $ids = [];
    for ($i = 0; $i < 25; $i++) {
        $amount = (string) mt_rand(1, 100000);
        if ($ids !== [] && mt_rand(0, 3) === 0) {
            $this->postJson("/api/v1/books/{$this->books}/journal-entries/".array_pop($ids).'/reverse',
                ['date' => '2027-06-30', 'reason' => 'x'], $this->headers)->assertCreated();
        } else {
            $ids[] = journal('2027-01-01', $amount, $amount)->assertCreated()->json('data.id');
        }
        expect(balance())->toBe(0);
    }
});

it('works out inclusive, compound and withholding tax', function () {
    $tax = fn (array $more) => $more + ['code' => 'T', 'kind' => 'standard', 'inclusive' => false, 'compound' => false];
    $amount = Money::ofMinor(10000, 'NGN');

    $stacked = TaxCalculator::calculate($amount, [$tax(['rate_bps' => 1000]), $tax(['rate_bps' => 500, 'compound' => true])]);
    $inside = TaxCalculator::calculate(Money::ofMinor(10750, 'NGN'), [$tax(['rate_bps' => 750, 'inclusive' => true])]);
    $held = TaxCalculator::calculate($amount, [$tax(['rate_bps' => 750]), $tax(['rate_bps' => 1000, 'kind' => 'withholding'])]);

    expect($stacked['gross']->amount)->toBe(11550)
        ->and([$inside['net']->amount, $inside['gross']->amount])->toBe([10000, 10750])
        ->and([$held['gross']->amount, $held['payable']->amount])->toBe([10750, 9750]);
});

it('lets an administrator read the books but not write to them', function () {
    [$admin] = staffMember($this, 'company_admin');
    $this->actingAs($admin);

    $this->getJson("/api/v1/books/{$this->books}", $this->headers)->assertOk();
    journal('2027-01-10', '5', '5')->assertForbidden();
});

it('keeps books from staff without ledger rights and from other companies', function () {
    [$agent] = staffMember($this, 'leasing_agent');
    $this->actingAs($agent);
    $this->getJson("/api/v1/books/{$this->books}", $this->headers)->assertForbidden();

    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $this->actingAs($bola);
    $this->getJson("/api/v1/books/{$this->books}", ['X-Organisation-Id' => $other->id, 'Accept' => 'application/json'])->assertNotFound();
});
