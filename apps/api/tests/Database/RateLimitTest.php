<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
});

it('counts signed-in people separately even from one address', function () {
    $this->withHeader('Origin', 'http://localhost:5173');
    [$ada, $bola] = array_map(
        fn (string $name) => User::create(['name' => $name, 'email' => "{$name}@example.test", 'password' => 'correct horse battery']),
        ['ada', 'bola'],
    );

    $first = $this->actingAs($ada, 'web')->getJson('/api/v1/me')->assertOk();
    $this->getJson('/api/v1/me')->assertHeader('X-RateLimit-Remaining', (int) $first->headers->get('X-RateLimit-Remaining') - 1);

    auth('web')->logout();
    app('auth')->forgetGuards();
    session()->flush();

    $this->actingAs($bola, 'web')->getJson('/api/v1/me')->assertOk()
        ->assertHeader('X-RateLimit-Remaining', $first->headers->get('X-RateLimit-Remaining'));
});
