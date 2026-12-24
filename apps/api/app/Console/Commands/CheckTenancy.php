<?php

namespace App\Console\Commands;

use App\Support\Database\CatalogueCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckTenancy extends Command
{
    protected $signature = 'db:check-tenancy';

    protected $description = 'Verify that every table is protected by row level security or listed as global';

    public function handle(CatalogueCheck $check): int
    {
        $problems = $check->run(DB::connection('migrator'), config('tenancy.global_tables'), config('tenancy.app_role'));

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        if ($problems === []) {
            $this->info('Tenancy catalogue check passed.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
