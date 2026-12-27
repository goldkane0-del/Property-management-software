<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Owner;
use App\Models\Party;
use App\Models\Tenant;
use App\Support\Access\PeopleScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Owners and tenants. The route says which of the two is meant. */
final class PeopleController
{
    private const KINDS = ['individual', 'company', 'trust', 'partnership', 'association'];

    private const FIELDS = ['kind', 'name', 'email', 'phone', 'address'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly PeopleScope $scope,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $table = $this->role($request).'s';
        $query = $this->query($request)->join('parties as p', 'p.id', '=', "{$table}.party_id")
            ->orderBy('p.name')->orderBy("{$table}.id")
            ->select(["{$table}.id", 'p.kind', 'p.name', 'p.email', 'p.phone', 'p.address']);
        if (! empty($data['search'])) {
            $like = '%'.addcslashes($data['search'], '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('p.name', 'ilike', $like)
                ->orWhere('p.email', 'ilike', $like)->orWhere('p.phone', 'ilike', $like));
        }

        return response()->json($query->paginate(25));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->present($request, $id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $party = Party::create($data);
        $record = $this->role($request) === 'owner'
            ? Owner::create(['party_id' => $party->id])
            : Tenant::create(['party_id' => $party->id, 'created_by' => (string) $request->user()?->getAuthIdentifier()]);
        $this->log($request, 'created', (string) $record->getKey(), ['name' => $party->name]);

        return response()->json(['data' => ['id' => $record->getKey()] + $party->only(self::FIELDS)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $record = $this->query($request)->findOrFail($id);
        $party = Party::query()->findOrFail($record->getAttribute('party_id'));
        $data = $this->validated($request);
        $before = $party->only(self::FIELDS);
        $party->update($data);
        $this->log($request, 'updated', $id, $data, $before);

        return response()->json(['data' => ['id' => $id] + $party->only(self::FIELDS)]);
    }

    public function addContact(Request $request, string $id): JsonResponse
    {
        $this->scope->tenants($request)->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'relationship' => ['required', 'string', 'max:64'],
            'phone' => ['required', 'string', 'max:32'],
        ]);
        DB::table('emergency_contacts')->insert($data + [
            'id' => (string) Str::uuid7(), 'organisation_id' => $this->context->organisationId(),
            'tenant_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($request, 'contact_added', $id, ['name' => $data['name']]);

        return response()->json(null, 201);
    }

    public function removeContact(Request $request, string $id, string $contactId): JsonResponse
    {
        $this->scope->tenants($request)->findOrFail($id);
        $deleted = DB::table('emergency_contacts')->where('organisation_id', $this->context->organisationId())
            ->where('tenant_id', $id)->where('id', $contactId)->delete();
        abort_if($deleted === 0, 404);
        $this->log($request, 'contact_removed', $id, []);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function present(Request $request, string $id): array
    {
        $record = $this->query($request)->findOrFail($id);
        $party = Party::query()->findOrFail($record->getAttribute('party_id'));
        $data = ['id' => $id] + $party->only(self::FIELDS);
        if ($this->role($request) === 'tenant') {
            $data['emergency_contacts'] = DB::table('emergency_contacts')
                ->where('organisation_id', $this->context->organisationId())->where('tenant_id', $id)
                ->orderBy('name')->get(['id', 'name', 'relationship', 'phone']);
        }

        return $data;
    }

    private function role(Request $request): string
    {
        return $request->is('api/v1/owners*') ? 'owner' : 'tenant';
    }

    /** @return Builder<Owner>|Builder<Tenant> */
    private function query(Request $request): Builder
    {
        return $this->role($request) === 'owner' ? $this->scope->owners($request) : $this->scope->tenants($request);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', Rule::in(self::KINDS)],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['present', 'nullable', 'email', 'max:255'],
            'phone' => ['present', 'nullable', 'string', 'max:32'],
            'address' => ['present', 'nullable', 'string', 'max:255'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>|null  $before
     */
    private function log(Request $request, string $verb, string $id, array $after, ?array $before = null): void
    {
        $role = $this->role($request);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), "{$role}.{$verb}", $role, $id, $before, $after);
    }
}
