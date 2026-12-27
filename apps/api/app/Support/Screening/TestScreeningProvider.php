<?php

namespace App\Support\Screening;

use Illuminate\Support\Str;

/** Exercises the flow without checking anyone. It never reports a pass or a fail. */
final class TestScreeningProvider implements ScreeningProvider
{
    public function name(): string
    {
        return 'test';
    }

    public function isTest(): bool
    {
        return true;
    }

    public function check(string $applicantName, ?string $email): ScreeningResult
    {
        return new ScreeningResult((string) Str::uuid7(), 'not_checked', 'Test driver: no checks were performed.');
    }
}
