<?php

namespace App\Support\Screening;

/** A tenant screening service. A real adapter is added once a country and provider are chosen. */
interface ScreeningProvider
{
    public function name(): string;

    /** True when no real checks are made. The product must say so wherever a result is shown. */
    public function isTest(): bool;

    public function check(string $applicantName, ?string $email): ScreeningResult;
}
