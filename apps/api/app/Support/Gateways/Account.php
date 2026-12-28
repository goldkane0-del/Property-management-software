<?php

namespace App\Support\Gateways;

use Illuminate\Support\Facades\Crypt;

/** One company's connection to a provider, with its secrets opened for use. */
final class Account
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly ?string $externalRef,
        public readonly ?string $secretKey,
        public readonly ?string $signingSecret,
    ) {}

    public static function from(object $row): self
    {
        /** @var \stdClass $row */
        $open = fn (?string $value) => $value === null ? null : Crypt::decryptString($value);

        return new self($row->id, $row->provider, $row->external_ref, $open($row->secret_key), $open($row->signing_secret));
    }
}
