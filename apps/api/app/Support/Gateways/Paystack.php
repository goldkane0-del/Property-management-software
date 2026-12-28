<?php

namespace App\Support\Gateways;

use Illuminate\Support\Facades\Http;

/** Paystack with each company's own keys, so the money settles to the company. */
final class Paystack implements Gateway
{
    private const API = 'https://api.paystack.co';

    public function keyWorks(string $secretKey): bool
    {
        return Http::withToken($secretKey)->timeout(20)->get(self::API.'/transaction', ['perPage' => 1])->successful();
    }

    public function start(Account $account, string $checkoutId, int $amount, string $currency, ?string $email, string $returnUrl): array
    {
        $response = Http::withToken((string) $account->secretKey)->timeout(20)->post(self::API.'/transaction/initialize', [
            'email' => $email, 'amount' => $amount, 'currency' => $currency, 'reference' => $checkoutId,
            'callback_url' => $returnUrl,
        ])->throw();

        return ['reference' => (string) $response->json('data.reference'), 'url' => (string) $response->json('data.authorization_url')];
    }

    public function confirm(Account $account, string $reference): array
    {
        $response = Http::withToken((string) $account->secretKey)->timeout(20)
            ->get(self::API.'/transaction/verify/'.rawurlencode($reference))->throw();

        return ['paid' => $response->json('data.status') === 'success', 'amount' => (int) $response->json('data.amount'),
            'currency' => (string) $response->json('data.currency')];
    }

    public function supports(string $currency): bool
    {
        return in_array($currency, ['NGN', 'GHS', 'ZAR', 'KES', 'USD'], true);
    }

    /**
     * Either signature Paystack sends: Paystack-Signature (a time and key id, signed with the
     * signing secret) or the older x-paystack-signature (signed with the secret key).
     */
    public static function signed(string $body, ?string $header, ?string $older, ?string $signingSecret, string $secretKey, int $now): bool
    {
        if ($header !== null && $signingSecret !== null) {
            $time = 0;
            $signatures = [];
            foreach (explode(',', $header) as $part) {
                [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
                if ($name === 't') {
                    $time = (int) $value;
                } elseif ($name === 'v1') {
                    $signatures[] = (string) (explode(':', $value, 2)[1] ?? '');
                }
            }
            $expected = hash_hmac('sha512', "{$time}.{$body}", $signingSecret);

            return abs($now - $time) <= 300
                && array_filter($signatures, fn (string $signature) => hash_equals($expected, $signature)) !== [];
        }

        return $older !== null && hash_equals(hash_hmac('sha512', $body, $secretKey), $older);
    }
}
