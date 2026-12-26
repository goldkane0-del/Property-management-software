<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A second factor belongs to the person, so it applies to every company they use. */
final class TwoFactor
{
    public function __construct(private readonly Totp $totp) {}

    /** Accepts an authenticator code or an unused recovery code, and consumes it. */
    public function consume(string $userId, ?string $code, ?string $recoveryCode): bool
    {
        return DB::transaction(function () use ($userId, $code, $recoveryCode) {
            // Locked, so two requests cannot use the same code.
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            if ($user->two_factor_secret === null) {
                return false;
            }

            if ($code !== null) {
                $step = $this->totp->verify($user->two_factor_secret, $code, now()->getTimestamp(), $user->two_factor_last_step);
                if ($step === null) {
                    return false;
                }
                $user->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            }

            $hashes = $user->two_factor_recovery_codes ?? [];
            $hash = hash('sha256', Str::lower(trim((string) $recoveryCode)));
            if (! in_array($hash, $hashes, true)) {
                return false;
            }
            $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($hashes, [$hash]))])->save();

            return true;
        });
    }

    /**
     * Replaces the recovery codes and returns them. Only their hashes are kept.
     *
     * @return list<string>
     */
    public function newRecoveryCodes(User $user): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(10)), range(1, 8));
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn (string $c) => hash('sha256', $c), $codes)])->save();

        return $codes;
    }
}
