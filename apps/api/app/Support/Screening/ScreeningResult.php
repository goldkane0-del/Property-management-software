<?php

namespace App\Support\Screening;

final readonly class ScreeningResult
{
    public function __construct(public string $reference, public string $status, public string $summary) {}
}
