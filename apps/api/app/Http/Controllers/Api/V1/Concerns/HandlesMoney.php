<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\Books;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/** What every controller that moves money does the same way. */
trait HandlesMoney
{
    /** Holds the books until the request commits, so two money movements cannot both pass a check. */
    private function books(string $id): Books
    {
        return Books::query()->lockForUpdate()->findOrFail($id);
    }

    private function amount(string $field, ?string $input, string $currency, bool $zero = false): int
    {
        try {
            $amount = Money::parse((string) $input, $currency)->amount;
        } catch (InvalidArgumentException|OverflowException) {
            $amount = -1;
        }
        if ($amount < ($zero ? 0 : 1)) {
            throw ValidationException::withMessages([$field => "Enter an amount in {$currency}".($zero ? '.' : ' above zero.')]);
        }

        return $amount;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string, string, ?object} The key, the request's fingerprint and what it already made.
     */
    private function repeat(Request $request, string $table, array $data): array
    {
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'An Idempotency-Key header holding a UUID is required.');
        $hash = hash('sha256', (string) json_encode($data));
        $earlier = $this->funds->table($table)->where('request_key', $key)->first();
        abort_if($earlier !== null && $earlier->request_hash !== $hash, 409, 'This key was already used for a different request.');

        return [$key, $hash, $earlier];
    }

    private function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /** @return array{amount: int, currency: string} */
    private function money(mixed $amount, string $currency): array
    {
        return ['amount' => (int) $amount, 'currency' => $currency];
    }
}
