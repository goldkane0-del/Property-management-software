<?php

namespace App\Support\Gateways;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Stripe Connect with direct charges: the platform's key acts for the company's own account,
 * so the money never passes through the platform.
 */
final class Stripe implements Gateway
{
    private const API = 'https://api.stripe.com/v1';

    public function configured(): bool
    {
        return (string) config('services.stripe.secret') !== '';
    }

    public function mode(): string
    {
        return str_starts_with((string) config('services.stripe.secret'), 'sk_live_') ? 'live' : 'test';
    }

    public function createAccount(string $idempotencyKey): string
    {
        return (string) $this->client()->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post(self::API.'/accounts', ['type' => 'standard'])->throw()->json('id');
    }

    public function onboardingLink(string $account, string $returnUrl): string
    {
        return (string) $this->client()->post(self::API.'/account_links', [
            'account' => $account, 'type' => 'account_onboarding', 'return_url' => $returnUrl, 'refresh_url' => $returnUrl,
        ])->throw()->json('url');
    }

    public function chargesEnabled(string $account): bool
    {
        return $this->client()->get(self::API."/accounts/{$account}")->throw()->json('charges_enabled') === true;
    }

    public function start(Account $account, string $checkoutId, int $amount, string $currency, ?string $email, string $returnUrl): array
    {
        $body = ['mode' => 'payment', 'success_url' => $returnUrl, 'cancel_url' => $returnUrl, 'client_reference_id' => $checkoutId,
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($currency), 'unit_amount' => $amount,
                'product_data' => ['name' => 'Rent and charges']]]]];
        if ($email !== null) {
            $body['customer_email'] = $email;
        }
        $response = $this->client()->withHeaders(['Stripe-Account' => (string) $account->externalRef, 'Idempotency-Key' => $checkoutId])
            ->post(self::API.'/checkout/sessions', $body)->throw();

        return ['reference' => (string) $response->json('id'), 'url' => (string) $response->json('url')];
    }

    public function confirm(Account $account, string $reference): array
    {
        $session = $this->client()->withHeaders(['Stripe-Account' => (string) $account->externalRef])
            ->get(self::API.'/checkout/sessions/'.rawurlencode($reference))->throw();

        return ['paid' => $session->json('payment_status') === 'paid', 'amount' => (int) $session->json('amount_total'),
            'currency' => strtoupper((string) $session->json('currency'))];
    }

    /** Stripe counts these currencies in other units than we do, so they are refused rather than guessed. */
    public function supports(string $currency): bool
    {
        return ! in_array($currency, ['ISK', 'UGX', 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'], true);
    }

    /** The Stripe-Signature header: a time and HMAC-SHA256 of "time.body". */
    public static function signed(string $body, string $header, string $secret, int $now): bool
    {
        $time = 0;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                $time = (int) $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($secret === '' || abs($now - $time) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$time}.{$body}", $secret);

        return array_filter($signatures, fn (string $signature) => hash_equals($expected, $signature)) !== [];
    }

    private function client(): PendingRequest
    {
        return Http::withToken((string) config('services.stripe.secret'))->asForm()->timeout(20);
    }
}
