<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Health\HealthCheck;
use Illuminate\Http\JsonResponse;

class HealthController
{
    public function __invoke(HealthCheck $health): JsonResponse
    {
        $checks = $health->run();
        $ok = ! in_array('fail', $checks, true);

        return response()
            ->json(['status' => $ok ? 'ok' : 'fail', 'checks' => $checks, 'checked_at' => now()->utc()->format('Y-m-d\TH:i:s\Z')], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
