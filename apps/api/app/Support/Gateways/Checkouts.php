<?php

namespace App\Support\Gateways;

use App\Models\Lease;
use App\Support\Audit\Audit;
use App\Support\Billing\Billing;
use App\Support\Database\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
