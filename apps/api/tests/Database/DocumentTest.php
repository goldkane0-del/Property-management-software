<?php

use App\Models\Membership;
use App\Models\User;
use App\Support\Access\AccessControl;
use App\Support\Access\OrganisationProvisioner;
use App\Support\Database\TenantContext;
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
    $this->property = $this->postJson('/api/v1/properties', ['legal_entity_id' => $entity, 'name' => 'Court',
        'type' => 'apartment', 'branch_id' => null, 'address_line' => '1 Road', 'city' => 'Ikeja', 'region' => null,
        'country' => 'NG', 'postal_code' => null, 'description' => null], $this->headers)->json('data.id');
});

function pdf(string $name = 'deed.pdf', string $text = 'first'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n{$text}\n%%EOF\n");
}

/** A real file, so its type is read from its content as it is for a genuine upload. */
function realFile(string $name, string $contents): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'doc');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, null, null, true);
}

function upload(object $test, ?string $property, array $with = [])
{
    return $test->post('/api/v1/documents', $with + ['file' => pdf(), 'title' => 'Deed', 'category' => 'property',
        'expires_on' => null, 'property_id' => $property, 'unit_id' => null], $test->headers);
}

function documentUser(object $test, string $role): array
{
    $user = User::create(['name' => $role, 'email' => "{$role}@example.test", 'password' => 'correct horse battery']);
    $id = app(TenantContext::class)->run($test->organisation->id, function () use ($user, $role) {
        $membership = Membership::create(['user_id' => $user->id, 'status' => 'active']);
        app(AccessControl::class)->setRoles($membership, [$role]);

        return $membership->id;
    });

    return [$user, $id];
}

it('stores a file, keeps earlier versions and returns the exact bytes', function () {
    $id = upload($this, $this->property)->assertCreated()->json('data.id');
    $this->post("/api/v1/documents/{$id}/versions", ['file' => pdf('deed-v2.pdf', 'second')], $this->headers)
        ->assertCreated()->assertJsonPath('data.version', 2);

    $this->getJson("/api/v1/documents/{$id}", $this->headers)->assertJsonCount(2, 'data.versions');
    $first = $this->get("/api/v1/documents/{$id}/versions/1/download", $this->headers)->assertOk();
    expect($first->streamedContent())->toContain('first')
        ->and($first->headers->get('content-disposition'))->toContain('attachment');
});

it('refuses disguised, unknown and oversized files and stores nothing', function () {
    $disguised = realFile('page.pdf', '<html><script>alert(1)</script></html>');
    upload($this, $this->property, ['file' => $disguised])->assertStatus(422);
    upload($this, $this->property, ['file' => UploadedFile::fake()->createWithContent('run.exe', 'MZ')])->assertStatus(422);
    upload($this, $this->property, ['file' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')])
        ->assertStatus(422);

    expect(Storage::disk('s3')->allFiles())->toBe([]);
});

it('finds documents that are expiring and hides archived ones', function () {
    upload($this, $this->property, ['title' => 'Insurance', 'expires_on' => now()->addDays(7)->toDateString()]);
    $old = upload($this, $this->property, ['title' => 'Survey'])->json('data.id');

    $this->getJson('/api/v1/documents?expiring=1', $this->headers)->assertJsonPath('total', 1);
    $this->getJson('/api/v1/documents?search=surv', $this->headers)->assertJsonPath('data.0.id', $old);
    $this->deleteJson("/api/v1/documents/{$old}", [], $this->headers)->assertNoContent();
    $this->getJson('/api/v1/documents', $this->headers)->assertJsonPath('total', 1);
});

it('follows property assignments and the role\'s permissions', function () {
    $mine = upload($this, $this->property)->json('data.id');
    $company = upload($this, null)->json('data.id');
    [$manager, $managerId] = documentUser($this, 'property_manager');
    [$maintenance] = documentUser($this, 'maintenance_staff');

    $this->actingAs($manager);
    $this->getJson('/api/v1/documents', $this->headers)->assertJsonPath('total', 0);
    $this->get("/api/v1/documents/{$mine}/versions/1/download", $this->headers)->assertNotFound();
    upload($this, $this->property)->assertNotFound();

    $this->actingAs($this->owner)->putJson("/api/v1/staff/{$managerId}/scopes",
        ['property_ids' => [$this->property], 'portfolio_ids' => []], $this->headers)->assertNoContent();
    $this->actingAs($manager);
    $this->getJson('/api/v1/documents', $this->headers)->assertJsonPath('total', 1);
    $this->getJson("/api/v1/documents/{$company}", $this->headers)->assertNotFound();
    upload($this, null)->assertForbidden();

    $this->actingAs($maintenance);
    upload($this, $this->property)->assertForbidden();
});

it('keeps documents inside their company', function () {
    $id = upload($this, $this->property)->json('data.id');
    $bola = User::create(['name' => 'Bola', 'email' => 'bola@example.test', 'password' => 'correct horse battery']);
    $other = app(OrganisationProvisioner::class)->create('Bola Lets', $bola->id);
    $headers = ['X-Organisation-Id' => $other->id, 'Accept' => 'application/json'];
    $this->actingAs($bola);

    $this->getJson("/api/v1/documents/{$id}", $headers)->assertNotFound();
    $this->get("/api/v1/documents/{$id}/versions/1/download", $headers)->assertNotFound();
    $this->post("/api/v1/documents/{$id}/versions", ['file' => pdf()], $headers)->assertNotFound();
    // Naming a company you do not belong to gives the same answer.
    $this->get("/api/v1/documents/{$id}/versions/1/download", $this->headers)->assertNotFound();
});
