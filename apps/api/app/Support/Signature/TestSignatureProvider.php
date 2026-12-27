<?php

namespace App\Support\Signature;

use Illuminate\Support\Str;

/** Exercises the flow without contacting anyone. It never reports a signature. */
final class TestSignatureProvider implements SignatureProvider
{
    public function name(): string
    {
        return 'test';
    }

    public function isTest(): bool
    {
        return true;
    }

    public function request(string $leaseId, array $signers): array
    {
        return ['reference' => (string) Str::uuid7(), 'status' => 'not_sent', 'summary' => 'Test driver: nothing was sent and nothing is signed.'];
    }
}
