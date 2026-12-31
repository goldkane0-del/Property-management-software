<?php

use App\Mail\WorkAssigned;
use App\Models\User;
use App\Support\Access\OrganisationProvisioner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    DB::connection('migrator')->statement('truncate users, organisations cascade');
    $this->travelTo('2027-03-20 12:00:00');
    Mail::fake();
    $this->owner = User::create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'correct horse battery']);
    $this->organisation = app(OrganisationProvisioner::class)->create('Ada Homes', $this->owner->id);
    $this->headers = ['X-Organisation-Id' => $this->organisation->id, 'Accept' => 'application/json'];
    $this->actingAs($this->owner);
    $this->entity = $this->postJson('/api/v1/legal-entities',
        ['name' => 'Ada Ltd', 'country' => 'NG', 'base_currency' => 'NGN'], $this->headers)->json('data.id');
    $this->books = $this->postJson('/api/v1/books', ['legal_entity_id' => $this->entity], $this->headers)->json('data.id');
    $this->property = house();
    $landlord = api('post', 'owners', ['kind' => 'individual', 'name' => 'Oyin', 'email' => null, 'phone' => null, 'address' => null])->json('data.id');
    api('post', "properties/{$this->property}/ownerships", ['owner_id' => $landlord, 'share' => '100', 'starts_on' => '2026-01-01', 'ends_on' => null])->assertCreated();
    // Anything over 100 needs approval.
    api('post', "properties/{$this->property}/agreements", ['owner_id' => $landlord, 'starts_on' => '2026-01-01', 'ends_on' => null,
        'fee_basis' => 'rent_collected', 'fee_rate' => '10', 'fee_amount' => null, 'reserve_amount' => null, 'approval_limit' => '100'])->assertCreated();
    $this->vendor = api('post', 'vendors', ['name' => 'Fix Ltd', 'categories' => ['plumbing']])->assertCreated()->json('data.id');
});

function api(string $method, string $path, array $data = [])
{
    return test()->json(strtoupper($method), "/api/v1/{$path}", $data, test()->headers);
}

function house(): string
{
    return api('post', 'properties', ['legal_entity_id' => test()->entity, 'name' => 'House', 'type' => 'single_family',
        'branch_id' => null, 'address_line' => '1 Road', 'city' => 'Ikeja', 'region' => null, 'country' => 'NG',
        'postal_code' => null, 'description' => null])->json('data.id');
}

function order(array $more = [])
{
    return api('post', 'work-orders', $more + ['property_id' => test()->property, 'title' => 'Leak', 'category' => 'plumbing',
        'priority' => 'urgent', 'vendor_id' => test()->vendor, 'estimate' => '80'])->assertCreated();
}

it('takes a repair from report to the ledger', function () {
    $report = api('post', 'maintenance-requests', ['property_id' => $this->property, 'title' => 'Leak', 'description' => 'Under the sink',
        'category' => 'plumbing', 'priority' => 'urgent'])->assertCreated()->json('data.id');
    $id = order(['request_id' => $report, 'estimate' => '250'])->assertJsonPath('data.status', 'awaiting_approval')->json('data.id');

    api('post', "work-orders/{$id}/status", ['status' => 'completed', 'note' => 'Done'])->assertStatus(409);
    api('post', "work-orders/{$id}/approve")->assertNoContent();
    api('post', "work-orders/{$id}/status", ['status' => 'completed', 'note' => 'Pipe replaced'])->assertNoContent();
    api('get', 'maintenance-requests')->assertJsonPath('data.0.status', 'resolved');

    $bill = fn (string $amount, string $reference) => api('post', "work-orders/{$id}/bill",
        ['amount' => $amount, 'reference' => $reference, 'issued_on' => '2027-03-20', 'due_on' => '2027-03-27']);
    $bill('300', 'F-1')->assertStatus(409);
    $bill('250', 'F-1')->assertCreated();
    $bill('250', 'F-2')->assertStatus(409);

    $balances = collect(api('get', "books/{$this->books}")->json('data.accounts'))
        ->mapWithKeys(fn (array $a) => [$a['code'] => $a['balance']['amount']])->filter()->all();
    // Charged to the owner's money and owed to the contractor.
    expect($balances)->toBe(['2200' => 25000, '2300' => -25000]);

    api('post', "work-orders/{$id}/review", ['rating' => 4])->assertNoContent();
    api('get', "vendors/{$this->vendor}")->assertJsonPath('data.completed', 1)->assertJsonPath('data.bills.0.reference', 'F-1');
    expect(api('get', "work-orders/{$id}")->json('data.history.*.action'))->toBe(['created', 'approved', 'completed', 'billed']);
});

it('lets maintenance staff see and do only the work assigned to them', function () {
    [$worker, $membership] = staffMember($this, 'maintenance_staff');
    $mine = order(['assignee_id' => $membership])->json('data.id');
    $other = order()->json('data.id');
    Mail::assertQueued(WorkAssigned::class, 1);

    $this->actingAs($worker);
    api('get', 'work-orders')->assertOk()->assertJsonPath('total', 1);
    api('get', 'maintenance-summary')->assertJsonPath('data.assigned_to_me', 1);
    api('get', "work-orders/{$other}")->assertNotFound();
    api('post', "work-orders/{$mine}/status", ['status' => 'cancelled'])->assertForbidden();
    api('post', "work-orders/{$mine}/status", ['status' => 'completed', 'note' => 'Done'])->assertNoContent();
    api('post', 'work-orders', ['property_id' => $this->property])->assertForbidden();
});

it('raises scheduled work once for each due date', function () {
    api('post', 'maintenance-schedules', ['property_id' => $this->property, 'title' => 'Service generator', 'category' => 'electrical',
        'priority' => 'normal', 'every_months' => 3, 'next_on' => '2027-01-01'])->assertCreated();
    api('post', 'maintenance-schedule-runs')->assertJsonPath('data.created', 1);
    api('post', 'maintenance-schedule-runs')->assertJsonPath('data.created', 0);
    api('get', 'maintenance-schedules')->assertJsonPath('data.0.next_on', '2027-04-01');
});

it('keeps a completed inspection as it was and raises repairs from defects', function () {
    $template = api('post', 'inspection-templates', ['name' => 'Move out', 'items' => "Walls\n\nFloors"])->assertCreated()->json('data.id');
    $id = api('post', 'inspections', ['property_id' => $this->property, 'kind' => 'move_out', 'scheduled_on' => '2027-03-20',
        'template_id' => $template])->assertCreated()->json('data.id');
    $items = api('get', "inspections/{$id}")->assertJsonCount(2, 'data.items')->json('data.items.*.id');

    api('post', "inspections/{$id}/complete", ['summary' => 'Fine'])->assertStatus(409);
    api('put', "inspections/{$id}/items/{$items[0]}", ['condition' => 'poor', 'note' => 'Crack', 'defect' => true])->assertNoContent();
    api('put', "inspections/{$id}/items/{$items[1]}", ['condition' => 'good', 'defect' => false])->assertNoContent();
    api('post', "inspections/{$id}/complete", ['summary' => 'One crack'])->assertNoContent();
    api('put', "inspections/{$id}/items/{$items[1]}", ['condition' => 'poor', 'defect' => true])->assertStatus(409);

    api('post', "inspections/{$id}/items/{$items[0]}/work-order")->assertCreated();
    api('post', "inspections/{$id}/items/{$items[0]}/work-order")->assertStatus(409);
});

it('stores photographs against a work order and hides them from outsiders', function () {
    Storage::fake('s3');
    $id = order()->json('data.id');
    $file = $this->post("/api/v1/work-orders/{$id}/files", ['kind' => 'before', 'file' => UploadedFile::fake()->image('before.jpg')], $this->headers)
        ->assertCreated()->json('data.id');
    api('get', "work-orders/{$id}/files")->assertJsonCount(1, 'data');
    $this->get("/api/v1/maintenance-files/{$file}", $this->headers)->assertOk();

    [$worker] = staffMember($this, 'maintenance_staff');
    $this->actingAs($worker);
    $this->get("/api/v1/maintenance-files/{$file}", $this->headers)->assertNotFound();
});
