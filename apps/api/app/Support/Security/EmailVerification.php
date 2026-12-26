<?php

namespace App\Support\Security;

use App\Mail\VerifyEmailAddress;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** A signed link: nothing to store, and it stops working if the address changes. */
final class EmailVerification
{
    public function send(User $user): void
    {
        $expires = now()->addDay()->getTimestamp();
        $query = http_build_query([
            'id' => $user->id, 'expires' => $expires, 'signature' => $this->sign($user, $expires),
        ]);
        $url = rtrim((string) config('app.frontend_url'), '/').'/verify-email#'.$query;

        Mail::to($user->email)->queue(new VerifyEmailAddress($url));
    }

    public function confirm(string $id, int $expires, string $signature): bool
    {
        $user = User::query()->find($id);

        if ($user === null || $expires < now()->getTimestamp() || ! hash_equals($this->sign($user, $expires), $signature)) {
            return false;
        }

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return true;
    }

    private function sign(User $user, int $expires): string
    {
        return hash_hmac('sha256', "verify|{$user->id}|{$user->email}|{$expires}", (string) config('app.key'));
    }
}
