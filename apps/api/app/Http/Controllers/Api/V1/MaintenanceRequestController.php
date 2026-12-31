<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Audit\Audit;
use App\Support\Maintenance\Work;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Problems reported. Tenants report through staff until their portal exists. */
final class MaintenanceRequestController
{
    public function __construct(private readonly Work $work, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['property_id' => ['nullable', 'uuid'], 'open' => ['nullable', 'boolean']]);
        $query = $this->work->visible($request, 'maintenance_requests')
            ->join('properties', 'properties.id', '=', 'maintenance_requests.property_id')
            ->orderByDesc('maintenance_requests.created_at')->orderByDesc('maintenance_requests.id');
        if (! empty($data['property_id'])) {
            $query->where('maintenance_requests.property_id', $data['property_id']);
        }
        if (! empty($data['open'])) {
            $query->whereIn('maintenance_requests.status', ['open', 'in_progress']);
        }
        $page = $query->paginate(25, ['maintenance_requests.*', 'properties.name as property']);
        $page->through(fn (object $row) => $this->present($row));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'], 'unit_id' => ['nullable', 'uuid'], 'tenant_id' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:150'], 'description' => ['required', 'string', 'max:4000'],
            'category' => ['required', Rule::in(Work::CATEGORIES)], 'priority' => ['required', Rule::in(Work::PRIORITIES)],
        ]);
        $this->work->property($request, $data['property_id'], $data['unit_id'] ?? null);
        // Only a tenant of a lease on this property can be named as reporting it.
        abort_if(! empty($data['tenant_id']) && ! $this->work->table('lease_tenants')
            ->join('leases', 'leases.id', '=', 'lease_tenants.lease_id')->where('leases.property_id', $data['property_id'])
            ->where('lease_tenants.tenant_id', $data['tenant_id'])->exists(), 404);
        $user = (string) $request->user()?->getAuthIdentifier();
        $id = $this->work->insert('maintenance_requests', $data + ['status' => 'open', 'created_by' => $user]);
        $this->audit->record($user, 'maintenance.reported', 'maintenance_request', $id);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['open', 'resolved', 'cancelled'])]]);
        $this->work->find($request, 'maintenance_requests', $id);
        abort_if($data['status'] !== 'open' && $this->work->table('work_orders')->where('request_id', $id)
            ->whereNotIn('status', ['completed', 'cancelled'])->exists(), 409, 'Finish or cancel its work orders first.');
        $this->work->update('maintenance_requests', $id, $data);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'maintenance.'.$data['status'], 'maintenance_request', $id);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        /** @var \stdClass $row */
        return ['id' => $row->id, 'property_id' => $row->property_id, 'property' => $row->property, 'unit_id' => $row->unit_id,
            'title' => $row->title, 'description' => $row->description, 'category' => $row->category,
            'priority' => $row->priority, 'status' => $row->status, 'reported_at' => $row->created_at];
    }
}
