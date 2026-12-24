<?php

use App\Support\Health\Heartbeat;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    app(Heartbeat::class)->beat('queue');
    app(Heartbeat::class)->beat('scheduler');
});

it('reports every dependency from real services', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertHeader('X-Request-Id')
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks', [
            'database' => 'ok', 'redis' => 'ok', 'queue' => 'ok', 'scheduler' => 'ok', 'storage' => 'ok',
        ]);
});

it('fails the worker and scheduler once their heartbeats are stale', function () {
    $this->travel(Heartbeat::MAX_AGE_SECONDS + 1)->seconds();

    $this->getJson('/api/v1/health')
        ->assertStatus(503)
        ->assertJsonPath('checks.queue', 'fail')
        ->assertJsonPath('checks.scheduler', 'fail')
        ->assertJsonPath('checks.database', 'ok');
});

it('reports unreachable storage without revealing why', function () {
    config(['filesystems.disks.s3.endpoint' => 'http://127.0.0.1:1']);
    Storage::forgetDisk('s3');

    $response = $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('checks.storage', 'fail');

    expect($response->getContent())->not->toContain('127.0.0.1');
});

it('limits how often health can be called', function () {
    foreach (range(1, 30) as $_) {
        $this->getJson('/api/v1/health');
    }

    $this->getJson('/api/v1/health')->assertStatus(429)->assertJsonPath('status', 429)->assertHeader('Retry-After');
});
