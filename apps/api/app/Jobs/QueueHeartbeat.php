<?php

namespace App\Jobs;

use App\Support\Health\Heartbeat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class QueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public function handle(Heartbeat $heartbeat): void
    {
        $heartbeat->beat('queue');
    }
}
