<?php

use App\Mail\PortalInvitation;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->travelTo('2027-03-20 12:00:00');
    Mail::fake();
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    // Inviting anyone needs a verified address.
    $this->owner->forceFill(['email_verified_at' => now()])->save();
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $this->entity = api('post', 'legal-entities', ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'])->json('data.id');
    api('post', 'books', ['legal_entity_id' => $this->entity])->assertCreated();
    $this->property = house();
    $this->unit = api('get', "properties/{$this->property}")->json('data.units.0.id');
    $this->tenant = api('post', 'tenants', ['kind' => 'individual', 'name' => 'Tola', 'email' => null, 'phone' => null, 'address' => null])->json('data.id');
});

/** Invites someone to a portal as the signed-in member, then accepts as a new person. */
function joinPortal(string $people, string $id, string $email, array $rights = []): User
{
    api('post', "{$people}/{$id}/portal-invitations", ['email' => $email] + $rights)->assertCreated();
    $url = null;
    Mail::assertQueued(PortalInvitation::class, function (PortalInvitation $mail) use (&$url, $email) {
        if ($mail->hasTo($email)) {
            $url = $mail->url;
        }

        return true;
    });
    $token = explode('#', (string) $url)[1];
    auth()->guard('web')->logout();
    test()->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/portal-invitations/accept', [
        'token' => $token, 'name' => 'Portal Person', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1',
    ])->assertNoContent();
    // The token works once.
    test()->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/portal-invitations/preview', ['token' => $token])->assertNotFound();
    // Later calls are made as whoever the test names, with no browser session.
    test()->flushHeaders()->flushSession();

    return User::query()->where('email', $email)->firstOrFail();
}

it('lets a tenant see only their own lease and report a problem on it', function () {
    $lease = draft('2027-01-01', null);
    step($lease, 'activate')->assertSuccessful();
    // Somebody else's current lease, in another house.
    $tenant = $this->tenant;
    $second = api('post', 'properties', ['legal_entity_id' => $this->entity, 'name' => 'Annex', 'type' => 'single_family',
        'branch_id' => null, 'address_line' => '2 Road', 'city' => 'Ikeja', 'region' => null, 'country' => 'NG',
        'postal_code' => null, 'description' => null])->assertCreated()->json('data.id');
    $this->unit = api('get', "properties/{$second}")->json('data.units.0.id');
    $this->tenant = api('post', 'tenants', ['kind' => 'individual', 'name' => 'Uche', 'email' => null, 'phone' => null, 'address' => null])->json('data.id');
    $other = draft('2027-01-01', null);
    step($other, 'activate')->assertSuccessful();
    $staff = auth()->user();

    $person = joinPortal('tenants', $tenant, 'renter@example.test');
    $this->actingAs($person);
    api('get', 'portal/tenant/overview')->assertOk()->assertJsonCount(1, 'data.leases')->assertJsonPath('data.leases.0.id', $lease);
    api('get', "portal/tenant/leases/{$lease}")->assertOk();
    api('get', "portal/tenant/leases/{$other}")->assertNotFound();
    api('post', 'portal/tenant/requests', ['lease_id' => $lease, 'title' => 'No water', 'description' => 'Since morning',
        'category' => 'plumbing', 'priority' => 'high'])->assertCreated();
    api('get', 'portal/tenant/requests')->assertJsonCount(1, 'data');
    // A portal account is not a staff membership.
    api('get', 'leases')->assertNotFound();
    api('get', 'portal/owner/overview')->assertNotFound();
    $this->getJson('/api/v1/me')->assertJsonPath('data.portals.0.kind', 'tenant')->assertJsonCount(0, 'data.organisations');

    $this->actingAs($staff);
    $account = api('get', "tenants/{$tenant}/portal-access")->assertJsonCount(1, 'data.accounts')->json('data.accounts.0.id');
    api('put', "tenants/{$tenant}/portal-access/{$account}", ['status' => 'suspended'])->assertNoContent();
    $this->actingAs($person);
    api('get', 'portal/tenant/overview')->assertNotFound();
});

it('shows a tenant only the documents that were shared with them', function () {
    Storage::fake('s3');
    $lease = draft('2027-01-01', null);
    step($lease, 'activate')->assertSuccessful();
    $tenant = $this->tenant;
    $document = upload($this, null, ['tenant_id' => $tenant, 'title' => 'Welcome', 'category' => 'other'])->assertCreated()->json('data.id');
    $staff = auth()->user();
    $person = joinPortal('tenants', $tenant, 'renter@example.test');

    $this->actingAs($person);
    api('get', 'portal/tenant/documents')->assertJsonCount(0, 'data');
    $this->get("/api/v1/portal/tenant/documents/{$document}/download", $this->headers)->assertNotFound();

    $this->actingAs($staff);
    api('put', "documents/{$document}/sharing", ['shared' => true])->assertNoContent();
    $this->actingAs($person);
    api('get', 'portal/tenant/documents')->assertJsonCount(1, 'data');
    $this->get("/api/v1/portal/tenant/documents/{$document}/download", $this->headers)->assertOk();
});

it('lets an owner approve work only when staff allowed it', function () {
    $property = $this->property;
    $owner = add('owners', 'Ola Owner');
    share($owner, '100', '2027-01-01')->assertSuccessful();
    api('post', "properties/{$property}/agreements", ['owner_id' => $owner, 'starts_on' => '2027-01-01', 'ends_on' => null,
        'fee_basis' => 'rent_collected', 'fee_rate' => '10', 'fee_amount' => null, 'reserve_amount' => null, 'approval_limit' => '100'])->assertCreated();
    $order = api('post', 'work-orders', ['property_id' => $property, 'title' => 'New roof', 'category' => 'structural',
        'priority' => 'high', 'estimate' => '500'])->assertCreated()->assertJsonPath('data.status', 'awaiting_approval')->json('data.id');
    $staff = auth()->user();

    $looker = joinPortal('owners', $owner, 'looker@example.test');
    $this->actingAs($looker);
    api('get', 'portal/owner/work-orders')->assertJsonPath('data.0.can_approve', false);
    api('post', "portal/owner/work-orders/{$order}/approve")->assertForbidden();

    $this->actingAs($staff);
    $approver = joinPortal('owners', $owner, 'approver@example.test', ['can_approve' => true]);
    $this->actingAs($approver);
    api('get', 'portal/owner/overview')->assertOk()->assertJsonCount(1, 'data.properties');
    api('get', 'portal/owner/statement?from=2027-01-01&to=2027-12-31')->assertOk();
    api('post', "portal/owner/work-orders/{$order}/approve")->assertNoContent();
    api('post', "portal/owner/work-orders/{$order}/approve")->assertStatus(409);
});
