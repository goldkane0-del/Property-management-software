<?php

namespace App\Support\Security;

/** Time-based one-time passwords (RFC 6238): SHA-1, 6 digits, 30 second steps. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD = 30;

    public function generateSecret(): string
    {
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    public function codeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $this->decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = (ord($hash[$offset]) & 0x7F) << 24
            | ord($hash[$offset + 1]) << 16
            | ord($hash[$offset + 2]) << 8
            | ord($hash[$offset + 3]);

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Returns the matching time step, allowing one step of clock drift either way,
     * or null. Steps up to $usedStep are refused so a code works only once.
     */
    public function verify(string $secret, string $code, int $timestamp, ?int $usedStep = null): ?int
    {
        $now = intdiv($timestamp, self::PERIOD);

        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (($usedStep === null || $step > $usedStep) && hash_equals($this->codeAt($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account)
            .'?'.http_build_query(['secret' => $secret, 'issuer' => $issuer], '', '&', PHP_QUERY_RFC3986);
    }

    private function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $character)), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr((int) bindec($chunk));
            }
        }

        return $bytes;
    }
}
