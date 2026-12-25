<?php

use App\Support\Security\Totp;

// The RFC 6238 test secret "12345678901234567890", in base32.
const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

it('matches the RFC 6238 test values', function (int $time, string $code) {
    expect((new Totp)->codeAt(RFC_SECRET, intdiv($time, 30)))->toBe($code);
})->with([[59, '287082'], [1111111109, '081804'], [1234567890, '005924'], [2000000000, '279037']]);

it('allows one step of drift and refuses a used code', function () {
    $totp = new Totp;
    $code = $totp->codeAt(RFC_SECRET, 100);

    expect($totp->verify(RFC_SECRET, $code, 101 * 30))->toBe(100)
        ->and($totp->verify(RFC_SECRET, $code, 102 * 30))->toBeNull()
        ->and($totp->verify(RFC_SECRET, $code, 100 * 30, 100))->toBeNull();
});
