<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Lease;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Billing\Billing;
use App\Support\Database\TenantContext;
use App\Support\Gateways\Account;
use App\Support\Gateways\Checkouts;
use App\Support\Money\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/**
 * Online payment links that staff send to tenants. Creating and checking one talks to the
 * provider, so those routes run outside the request transaction.
 */
final class CheckoutController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Billing $billing,
        private readonly Checkouts $checkouts,
        private readonly PropertyScope $properties,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['lease_id' => ['required', 'uuid']]);
        $this->lease($request, $data['lease_id']);

        return response()->json(['data' => $this->billing->table('checkouts')->where('lease_id', $data['lease_id'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()->map(fn (object $row) => $this->present($row))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lease_id' => ['required', 'uuid'],
            'gateway_account_id' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'max:24'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'An Idempotency-Key header holding a UUID is required.');
        $hash = hash('sha256', (string) json_encode($data));
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();

        [$id, $account, $amount, $currency, $done] = $this->context->run($organisation, function () use ($request, $data, $key, $hash, $user) {
            $lease = $this->lease($request, $data['lease_id']);
            $earlier = $this->billing->table('checkouts')->where('request_key', $key)->first();
            abort_if($earlier !== null && $earlier->request_hash !== $hash, 409, 'This key was already used for a different request.');
            $row = $this->billing->table('gateway_accounts')->where('id', $data['gateway_account_id'])->first();
            abort_if($row === null, 404);
            if ($earlier !== null && $earlier->url !== null) {
                return [$earlier->id, null, 0, '', true];
            }
            abort_if($lease->status === 'draft', 409, 'A draft lease cannot take payments.');
            abort_unless((bool) $row->ready, 409, 'This provider account is not ready to take payments.');
            $books = $this->billing->books($lease);
            abort_if(is_string($books), 409, is_string($books) ? $books : '');
            abort_unless($row->books_id === $books->id, 409, 'That account belongs to another legal entity.');
            abort_unless($this->checkouts->gateway((string) $row->provider)->supports($lease->currency), 409,
                "This provider cannot take {$lease->currency} here.");
            abort_if(! $this->billing->hasRate($books, $lease->currency, now()->toDateString()), 409,
                "Add a spot rate from {$lease->currency} to {$books->base_currency} first.");
            if ($row->provider === 'paystack' && empty($data['email'])) {
                throw ValidationException::withMessages(['email' => 'Paystack needs the payer\'s email address.']);
            }
            try {
                $amount = Money::parse($data['amount'], $lease->currency)->amount;
            } catch (InvalidArgumentException|OverflowException) {
                $amount = 0;
            }
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => "Enter an amount in {$lease->currency} above zero."]);
            }
            $id = $earlier->id ?? $this->billing->insert('checkouts', [
                'gateway_account_id' => $row->id, 'lease_id' => $lease->id, 'currency' => $lease->currency, 'amount' => $amount,
                'email' => $data['email'] ?? null, 'status' => 'pending', 'request_key' => $key, 'request_hash' => $hash,
                'created_by' => $user,
            ]);
            $this->audit->record($user, 'checkout.created', 'checkout', $id, after: $data);

            return [$id, Account::from($row), $amount, $lease->currency, false];
        }, userId: $user);

        if (! $done && $account !== null) {
            try {
                $started = $this->checkouts->gateway($account->provider)->start($account, $id, $amount, $currency,
                    $data['email'] ?? null, rtrim((string) config('app.frontend_url'), '/').'/payment-return');
            } catch (RequestException|ConnectionException $error) {
                report($error);
                // Stays pending: sending the same request again retries with the same reference.
                abort(502, 'The payment provider could not be reached or refused the request.');
            }
            $this->context->run($organisation, fn () => $this->billing->table('checkouts')->where('id', $id)->update([
                'status' => 'open', 'provider_ref' => $started['reference'], 'url' => $started['url'], 'updated_at' => now(),
            ]), userId: $user);
        }

        return response()->json(['data' => $this->context->run($organisation,
            fn () => $this->present($this->billing->table('checkouts')->where('id', $id)->first() ?? abort(404)), userId: $user)], 201);
    }

    /** Asks the provider now, for when a notification has not arrived. */
    public function check(Request $request, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->context->run($organisation, function () use ($request, $id) {
            $row = $this->billing->table('checkouts')->where('id', $id)->first();
            abort_if($row === null, 404);
            $this->lease($request, (string) $row->lease_id);
        }, userId: $user);
        try {
            $status = $this->checkouts->settle($organisation, $id);
        } catch (RequestException|ConnectionException $error) {
            report($error);
            abort(502, 'The payment provider could not be reached.');
        }

        return response()->json(['data' => ['status' => $status]]);
    }

    private function lease(Request $request, string $id): Lease
    {
        return Lease::query()->whereIn('property_id', $this->properties->properties($request)->select('properties.id'))
            ->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        /** @var \stdClass $row */
        return ['id' => $row->id, 'amount' => ['amount' => (int) $row->amount, 'currency' => $row->currency],
            'status' => $row->status, 'url' => $row->status === 'open' ? $row->url : null, 'problem' => $row->problem,
            'created_at' => $row->created_at];
    }
}
