<?php

use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    Storage::fake('s3');
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
    $this->property = $this->postJson('/api/v1/properties', ['legal_entity_id' => $entity, 'name' => 'House',
        'type' => 'single_family', 'branch_id' => null, 'address_line' => '1 Road', 'city' => 'Ikeja', 'region' => null,
        'country' => 'NG', 'postal_code' => null, 'description' => null], $this->headers)
        ->assertJsonPath('data.status', 'active')->json('data.id');
    $this->unit = $this->getJson("/api/v1/properties/{$this->property}", $this->headers)->json('data.units.0.id');
});

/** A one-pixel PNG, so the type is read from real content. */
function png(string $name = 'front.png'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'img');
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    return new UploadedFile($path, $name, null, null, true);
}

it('stores photos of a property or unit, images only', function () {
    $url = "/api/v1/properties/{$this->property}/photos";
    $id = $this->post($url, ['file' => png(), 'unit_id' => $this->unit, 'caption' => 'Front'], $this->headers)
        ->assertCreated()->json('data.id');
    $fake = tempnam(sys_get_temp_dir(), 'img');
    file_put_contents($fake, '<svg onload="alert(1)"/>');
    $this->post($url, ['file' => new UploadedFile($fake, 'x.png', null, null, true)], $this->headers)->assertStatus(422);

    $this->get("/api/v1/photos/{$id}", $this->headers)->assertOk()->assertHeader('content-type', 'image/png');
    $this->deleteJson("/api/v1/photos/{$id}", [], $this->headers)->assertNoContent();
    expect(Storage::disk('s3')->allFiles())->toBe([]);
});

it('keeps amenities of the property apart from those of a unit', function () {
    $pool = $this->postJson('/api/v1/amenities', ['name' => 'Pool', 'kind' => 'facility'], $this->headers)->json('data.id');
    $url = "/api/v1/properties/{$this->property}/amenities";
    $this->putJson($url, ['unit_id' => null, 'amenity_ids' => [$pool]], $this->headers)->assertNoContent();
    $this->putJson($url, ['unit_id' => $this->unit, 'amenity_ids' => [$pool]], $this->headers)->assertNoContent();
    $this->putJson($url, ['unit_id' => $this->unit, 'amenity_ids' => []], $this->headers)->assertNoContent();

    $this->getJson($url, $this->headers)->assertJsonPath('data.property', [$pool])->assertJsonPath('data.units', []);
});

it('records valuations as exact amounts in the property currency', function () {
    $url = "/api/v1/properties/{$this->property}/valuations";
    $body = ['valued_on' => '2026-01-31', 'amount' => '2500000.50', 'note' => null];

    $this->postJson($url, $body, $this->headers)->assertCreated()
        ->assertJsonPath('data.value', ['amount' => 250000050, 'currency' => 'NGN']);
    $this->postJson($url, ['amount' => '1.234'] + $body, $this->headers)->assertStatus(422);
    $this->postJson($url, ['amount' => '0'] + $body, $this->headers)->assertStatus(422);
    $this->getJson($url, $this->headers)->assertJsonCount(1, 'data');
});

it('hides these from other companies', function () {
    $photo = $this->post("/api/v1/properties/{$this->property}/photos", ['file' => png()], $this->headers)->json('data.id');
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $headers = ['X-Organisation-Id' => $other->id, 'Accept' => 'application/json'];
    $this->actingAs($bola);

    $this->get("/api/v1/photos/{$photo}", $headers)->assertNotFound();
    $this->getJson("/api/v1/properties/{$this->property}/valuations", $headers)->assertNotFound();
    $this->getJson("/api/v1/properties/{$this->property}/amenities", $headers)->assertNotFound();
});
