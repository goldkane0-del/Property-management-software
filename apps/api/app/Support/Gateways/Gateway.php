<?php

namespace App\Support\Gateways;

/**
 * An online payment provider. Calls go over the network, so none is made inside a database
 * transaction. Built against the providers' documentation; not yet run against them.
 */
interface Gateway
{
    /**
     * Opens a hosted payment page.
     *
     * @return array{reference: string, url: string}
     */
    public function start(Account $account, string $checkoutId, int $amount, string $currency, ?string $email, string $returnUrl): array;

    /** @return array{paid: bool, amount: int, currency: string} What the provider itself says happened. */
    public function confirm(Account $account, string $reference): array;

    public function supports(string $currency): bool;
}
