<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Gateways\Paystack;
use App\Support\Gateways\Stripe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Connecting a company's Stripe or Paystack account. The writing routes run outside the request
 * transaction, because they talk to the provider.
 */
final class GatewayController
{
    public function __construct(private readonly TenantContext $context, private readonly Audit $audit) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => DB::table('gateway_accounts as g')
            ->join('books as b', 'b.id', '=', 'g.books_id')->join('legal_entities as e', 'e.id', '=', 'b.legal_entity_id')
            ->where('g.organisation_id', $this->context->organisationId())->orderBy('e.name')->orderBy('g.provider')
            ->get(['g.id', 'g.books_id', 'g.provider', 'g.mode', 'g.ready', 'e.name'])
            ->map(fn (object $row) => $this->present($row))]);
    }

    public function store(Request $request, Stripe $stripe, Paystack $paystack): JsonResponse
    {
        $data = $request->validate([
            'books_id' => ['required', 'uuid'],
            'provider' => ['required', Rule::in(['stripe', 'paystack'])],
            'secret_key' => ['required_if:provider,paystack', 'nullable', 'string', 'max:200', 'regex:/^sk_(test|live)_\w+$/'],
            'signing_secret' => ['nullable', 'string', 'max:200', 'starts_with:whsec_'],
        ]);
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $mode = $data['provider'] === 'stripe' ? $stripe->mode() : (str_starts_with((string) $data['secret_key'], 'sk_live_') ? 'live' : 'test');
        abort_if($data['provider'] === 'stripe' && ! $stripe->configured(), 409, 'Stripe is not set up on this server yet.');

        $existing = $this->context->run($organisation, function () use ($data, $mode) {
            abort_unless(DB::table('books')->where('id', $data['books_id'])->exists(), 404);

            return DB::table('gateway_accounts')->where('books_id', $data['books_id'])
                ->where('provider', $data['provider'])->where('mode', $mode)->first();
        }, userId: $user);
        $id = $existing->id ?? (string) Str::uuid7();

        $values = ['ready' => false];
        if ($data['provider'] === 'paystack') {
            if (! $paystack->keyWorks((string) $data['secret_key'])) {
                throw ValidationException::withMessages(['secret_key' => 'Paystack did not accept this key.']);
            }
            $values = ['ready' => true, 'secret_key' => Crypt::encryptString((string) $data['secret_key']),
                'signing_secret' => empty($data['signing_secret']) ? null : Crypt::encryptString($data['signing_secret'])];
        } elseif ($existing === null) {
            // Created by us, so a company cannot claim an account that is not theirs.
            $values['external_ref'] = $stripe->createAccount($id);
        }

        $this->context->run($organisation, function () use ($existing, $id, $data, $mode, $values, $user, $organisation) {
            if ($existing === null) {
                DB::table('gateway_routes')->insert(['id' => $id, 'provider' => $data['provider'],
                    'external_ref' => $values['external_ref'] ?? null, 'organisation_id' => $organisation]);
                DB::table('gateway_accounts')->insert($values + ['id' => $id, 'organisation_id' => $organisation,
                    'books_id' => $data['books_id'], 'provider' => $data['provider'], 'mode' => $mode,
                    'created_at' => now(), 'updated_at' => now()]);
            } elseif ($data['provider'] === 'paystack') {
                DB::table('gateway_accounts')->where('id', $id)->update($values + ['updated_at' => now()]);
            }
            $this->audit->record($user, 'gateway.connected', 'gateway_account', $id,
                after: ['provider' => $data['provider'], 'mode' => $mode]);
        }, userId: $user);

        $url = null;
        if ($data['provider'] === 'stripe') {
            $reference = $existing->external_ref ?? $values['external_ref'];
            $url = $stripe->onboardingLink((string) $reference, $this->returnUrl());
        }

        return response()->json(['data' => ['id' => $id, 'onboarding_url' => $url]], 201);
    }

    /** Asks Stripe whether the company has finished setting up its account. */
    public function check(Request $request, Stripe $stripe, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $account = $this->context->run($organisation, fn () => DB::table('gateway_accounts')->where('id', $id)
            ->where('provider', 'stripe')->first(), userId: $user);
        abort_if($account === null, 404);
        $ready = $stripe->chargesEnabled((string) $account->external_ref);
        $this->context->run($organisation, fn () => DB::table('gateway_accounts')->where('id', $id)
            ->update(['ready' => $ready, 'updated_at' => now()]), userId: $user);

        return response()->json(['data' => ['ready' => $ready]]);
    }

    private function returnUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/accounting';
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        /** @var \stdClass $row */
        return ['id' => $row->id, 'books_id' => $row->books_id, 'entity' => $row->name, 'provider' => $row->provider,
            'mode' => $row->mode, 'ready' => (bool) $row->ready,
            // Where the company tells Paystack to send notifications. Stripe's is set once for the server.
            'webhook_url' => $row->provider === 'paystack'
                ? rtrim((string) config('app.url'), '/')."/api/v1/webhooks/paystack/{$row->id}" : null];
    }
}
