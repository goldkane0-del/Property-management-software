<?php

use App\Jobs\QueueHeartbeat;
use App\Support\Health\Heartbeat;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => app(Heartbeat::class)->beat('scheduler'))->everyMinute()->name('scheduler-heartbeat');
Schedule::job(new QueueHeartbeat)->everyMinute();
