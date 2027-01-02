<?php

namespace App\Support\Gateways;

use App\Models\Lease;
use App\Support\Audit\Audit;
use App\Support\Billing\Billing;
use App\Support\Database\TenantContext;
use App\Support\Money\Money;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/** Turns a provider's "it was paid" into a receipt, once, after asking the provider itself. */
final class Checkouts
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Billing $billing,
        private readonly Audit $audit,
    ) {}

    public function gateway(string $provider): Gateway
    {
        return $provider === 'stripe' ? new Stripe : new Paystack;
    }

    /**
     * Records a payment link and asks the provider for its address. Must be called outside a
     * transaction. $find returns the lease, having checked that the caller may pay it.
     *
     * @param  array<string, mixed>  $data  lease_id, gateway_account_id, amount and email.
     * @param  Closure(): Lease  $find
     * @return string The checkout's ID.
     */
    public function create(string $organisation, string $user, string $key, string $hash, array $data, Closure $find): string
    {
        [$id, $account, $amount, $currency, $done] = $this->context->run($organisation, function () use ($data, $key, $hash, $user, $find) {
            $lease = $find();
            $earlier = $this->billing->table('checkouts')->where('request_key', $key)->first();
            abort_if($earlier !== null && $earlier->request_hash !== $hash, 409, 'This key was already used for a different request.');
            $row = $this->billing->table('gateway_accounts')->where('id', $data['gateway_account_id'])->first();
            abort_if($row === null, 404);
            if ($earlier !== null && $earlier->url !== null) {
                return [$earlier->id, Account::from($row), 0, '', true];
            }
            abort_if($lease->status === 'draft', 409, 'A draft lease cannot take payments.');
            abort_unless((bool) $row->ready, 409, 'This provider account is not ready to take payments.');
            $books = $this->billing->books($lease);
            abort_if(is_string($books), 409, is_string($books) ? $books : '');
            abort_unless($row->books_id === $books->id, 409, 'That account belongs to another legal entity.');
            abort_unless($this->gateway((string) $row->provider)->supports($lease->currency), 409,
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

        if (! $done) {
            try {
                $started = $this->gateway($account->provider)->start($account, $id, $amount, $currency,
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

        return $id;
    }

    /**
     * Must be called outside a transaction.
     *
     * @param  array{id: string, type: string}|null  $event  The notification that prompted this.
     * @return string The checkout's status afterwards.
     */
    public function settle(string $organisation, string $checkoutId, ?array $event = null): string
    {
        [$checkout, $account] = $this->context->run($organisation, function () use ($checkoutId) {
            $checkout = $this->billing->table('checkouts')->where('id', $checkoutId)->first();
            abort_if($checkout === null, 404);

            return [$checkout, Account::from($this->billing->table('gateway_accounts')->where('id', $checkout->gateway_account_id)->first()
                ?? abort(404))];
        });
        /** @var \stdClass $checkout */
        if ($checkout->status === 'paid' || $checkout->provider_ref === null) {
            return $checkout->status;
        }
        $result = $this->gateway($account->provider)->confirm($account, $checkout->provider_ref);
        if (! $result['paid']) {
            return $checkout->status;
        }

        return $this->context->run($organisation, function () use ($checkout, $account, $result, $event) {
            $lease = Lease::query()->lockForUpdate()->findOrFail($checkout->lease_id);
            $row = $this->billing->table('checkouts')->where('id', $checkout->id)->lockForUpdate()->first();
            /** @var \stdClass $row */
            if ($event !== null) {
                DB::table('integration_events')->insertOrIgnore(['id' => (string) Str::uuid7(),
                    'organisation_id' => $this->context->organisationId(), 'provider' => $account->provider,
                    'event_id' => $event['id'], 'type' => $event['type'], 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($row->status === 'paid') {
                return 'paid';
            }
            $update = fn (array $values) => $this->billing->table('checkouts')->where('id', $row->id)
                ->update($values + ['updated_at' => now()]);
            // A different amount or currency is for a person to look at, not to book.
            if ($result['amount'] !== (int) $row->amount || $result['currency'] !== $row->currency) {
                $update(['status' => 'review', 'problem' => "The provider reports {$result['currency']} {$result['amount']} in minor units."]);

                return 'review';
            }
            $books = $this->billing->books($lease);
            if (is_string($books)) {
                $update(['status' => 'review', 'problem' => $books]);

                return 'review';
            }
            $payment = $this->billing->receive($books, $lease, [
                'received_on' => now()->toDateString(), 'method' => $account->provider, 'reference' => $row->provider_ref,
                'amount' => (int) $row->amount, 'request_key' => $row->id, 'request_hash' => hash('sha256', $row->id),
            ], $row->created_by);
            $update(['status' => 'paid', 'payment_id' => $payment, 'problem' => null]);
            $this->audit->record($row->created_by, 'payment.received_online', 'payment', $payment,
                after: ['provider' => $account->provider]);

            return 'paid';
        }, userId: $checkout->created_by);
    }
}
