<?php

namespace App\Console\Commands;

use App\Support\Config\EnvironmentValidator;
use Illuminate\Console\Command;

class CheckConfig extends Command
{
    protected $signature = 'system:check-config';

    protected $description = 'Stop with a clear message if required settings are missing or unsafe';

    public function handle(EnvironmentValidator $validator): int
    {
        $problems = $validator->problems($validator->current(), app()->environment());

        foreach ($problems as $problem) {
            $this->error("Configuration error: {$problem}");
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
