<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Branch;
use App\Models\Membership;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class BranchController
{
    public function __construct(private readonly TenantContext $context, private readonly Audit $audit) {}

    public function index(): JsonResponse
    {
        return response()->json(Branch::query()->whereNull('archived_at')->orderBy('name')->paginate(25, ['id', 'name']));
    }

    public function store(Request $request): JsonResponse
    {
        $branch = Branch::create($this->validated($request));
        $this->log($request, 'branch.created', $branch, null, ['name' => $branch->name]);

        return response()->json(['data' => ['id' => $branch->id, 'name' => $branch->name]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $branch = Branch::query()->whereNull('archived_at')->findOrFail($id);
        $before = ['name' => $branch->name];
        $branch->update($this->validated($request, $branch->id));
        $this->log($request, 'branch.updated', $branch, $before, ['name' => $branch->name]);

        return response()->json(['data' => ['id' => $branch->id, 'name' => $branch->name]]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $branch = Branch::query()->whereNull('archived_at')->findOrFail($id);
        $branch->update(['archived_at' => now()]);
        Membership::query()->where('branch_id', $branch->id)->update(['branch_id' => null]);
        $this->log($request, 'branch.archived', $branch, ['name' => $branch->name], null);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?string $ignore = null): array
    {
        return $request->validate(['name' => [
            'required', 'string', 'max:255',
            Rule::unique('branches', 'name')->where('organisation_id', $this->context->organisationId())->ignore($ignore),
        ]]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function log(Request $request, string $action, Branch $branch, ?array $before, ?array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'branch', $branch->id, $before, $after);
    }
}
