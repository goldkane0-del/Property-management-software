<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Database\TenantContext;
use App\Support\Gateways\Account;
use App\Support\Gateways\Checkouts;
use App\Support\Gateways\Paystack;
use App\Support\Gateways\Stripe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notifications from the providers. There is no signed-in user: the signature on the raw body
 * is checked before anything in it is believed, and payment is then confirmed with the provider.
 * An error answer makes the provider try again.
 */
final class WebhookController
{
    public function __construct(private readonly TenantContext $context, private readonly Checkouts $checkouts) {}

    public function stripe(Request $request): JsonResponse
    {
        $body = $request->getContent();
        abort_unless(Stripe::signed($body, (string) $request->header('Stripe-Signature'),
            (string) config('services.stripe.webhook_secret'), now()->getTimestamp()), 401);
        $event = (array) json_decode($body, true);
        $type = (string) ($event['type'] ?? '');
        $object = (array) data_get($event, 'data.object');
        $route = DB::table('gateway_routes')->where('provider', 'stripe')
            ->where('external_ref', (string) ($event['account'] ?? ''))->first();
        if ($route === null) {
            return response()->json(['received' => true]);
        }

        if ($type === 'account.updated') {
            $this->context->run((string) $route->organisation_id, fn () => DB::table('gateway_accounts')->where('id', $route->id)
                ->update(['ready' => ($object['charges_enabled'] ?? false) === true, 'updated_at' => now()]));
        } elseif (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            $this->settle((string) $route->organisation_id, (string) $route->id, (string) ($object['client_reference_id'] ?? ''),
                ['id' => (string) ($event['id'] ?? ''), 'type' => $type]);
        }

        return response()->json(['received' => true]);
    }

    public function paystack(Request $request, string $id): JsonResponse
    {
        $route = DB::table('gateway_routes')->where('provider', 'paystack')->where('id', $id)->first();
        abort_if($route === null, 404);
        $organisation = (string) $route->organisation_id;
        $account = $this->context->run($organisation,
            fn () => Account::from(DB::table('gateway_accounts')->where('id', $id)->first() ?? abort(404)));
        $body = $request->getContent();
        abort_unless(Paystack::signed($body, $request->header('Paystack-Signature'), $request->header('x-paystack-signature'),
            $account->signingSecret, (string) $account->secretKey, now()->getTimestamp()), 401);
        $event = (array) json_decode($body, true);
        if (($event['event'] ?? '') === 'charge.success') {
            $this->settle($organisation, $id, (string) data_get($event, 'data.reference'),
                ['id' => (string) data_get($event, 'data.id'), 'type' => 'charge.success']);
        }

        return response()->json(['received' => true]);
    }

    /**
     * Only a checkout made through this same account is touched, so one company's keys can
     * never mark another's as paid.
     *
     * @param  array{id: string, type: string}  $event
     */
    private function settle(string $organisation, string $accountId, string $checkoutId, array $event): void
    {
        $ours = Str::isUuid($checkoutId) && $this->context->run($organisation, fn () => DB::table('checkouts')
            ->where('id', $checkoutId)->where('gateway_account_id', $accountId)->exists());
        if ($ours) {
            $this->checkouts->settle($organisation, $checkoutId, $event);
        }
    }
}
