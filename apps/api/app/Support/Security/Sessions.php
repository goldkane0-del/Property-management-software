<?php

namespace App\Support\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Decides whether a cookie session is older than a revocation. */
final class Sessions
{
    public const SIGNED_IN_AT = 'signed_in_at';

    public static function now(): int
    {
        return (int) now()->getPreciseTimestamp(6);
    }

    public static function revoked(Request $request, ?int $revokedAt): bool
    {
        return $revokedAt !== null && $request->hasSession()
            && $revokedAt > (int) $request->session()->get(self::SIGNED_IN_AT, 0);
    }

    /** Ends this session only. */
    public static function end(Request $request): never
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        abort(401, 'Sign in again.');
    }
}
