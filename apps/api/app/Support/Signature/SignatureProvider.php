<?php

namespace App\Support\Signature;

/** An electronic signature service. A real adapter is added once a provider is chosen. */
interface SignatureProvider
{
    public function name(): string;

    /** True when nothing is really sent. The product must say so wherever a request is shown. */
    public function isTest(): bool;

    /**
     * @param  list<string>  $signers
     * @return array{reference: string, status: string, summary: string}
     */
    public function request(string $leaseId, array $signers): array;
}
