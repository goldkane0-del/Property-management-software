<?php

it('uses the standard error shape for unknown routes', function () {
    $this->get('/api/v1/nope')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['type', 'title', 'status', 'request_id']);
});

it('does not leak internal errors', function () {
    Route::get('/api/v1/boom', fn () => throw new RuntimeException('secret detail'));

    $response = $this->getJson('/api/v1/boom')->assertStatus(500);

    expect($response->getContent())->not->toContain('secret detail');
});

it('ignores a request ID supplied by the client', function () {
    $response = $this->withHeader('X-Request-Id', 'forged')->getJson('/api/v1/nope');

    expect($response->headers->get('X-Request-Id'))->not->toBe('forged');
});
