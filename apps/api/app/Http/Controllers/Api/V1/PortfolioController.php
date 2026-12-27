<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Membership;
use App\Models\Portfolio;
use App\Support\Access\Permissions;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Leasing\Occupancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class PortfolioController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $scope,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->visible($request)->orderBy('name')->get()
            ->map(fn (Portfolio $portfolio) => $this->present($request, $portfolio))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $portfolio = Portfolio::create($data);
        $this->log($request, 'portfolio.created', $portfolio, $data);

        return response()->json(['data' => $this->present($request, $portfolio)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $portfolio = $this->visible($request)->findOrFail($id);
        $data = $this->validated($request, $portfolio->id);
        $portfolio->update($data);
        $this->log($request, 'portfolio.updated', $portfolio, $data);

        return response()->json(['data' => $this->present($request, $portfolio)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $portfolio = $this->visible($request)->findOrFail($id);
        foreach (['portfolio_properties', 'membership_scopes'] as $table) {
            DB::table($table)->where('organisation_id', $this->context->organisationId())->where('portfolio_id', $portfolio->id)->delete();
        }
        $portfolio->delete();
        $this->log($request, 'portfolio.deleted', $portfolio, ['name' => $portfolio->name]);

        return response()->json(null, 204);
    }

    public function setProperties(Request $request, string $id): JsonResponse
    {
        $portfolio = $this->visible($request)->findOrFail($id);
        $organisation = $this->context->organisationId();
        $data = $request->validate([
            'property_ids' => ['present', 'array'],
            'property_ids.*' => ['bail', 'uuid', 'distinct', Rule::exists('properties', 'id')->where('organisation_id', $organisation)],
        ]);

        DB::table('portfolio_properties')->where('organisation_id', $organisation)->where('portfolio_id', $portfolio->id)->delete();
        foreach ($data['property_ids'] as $property) {
            DB::table('portfolio_properties')->insert([
                'id' => (string) Str::uuid7(), 'organisation_id' => $organisation, 'portfolio_id' => $portfolio->id,
                'property_id' => $property, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->log($request, 'portfolio.properties_changed', $portfolio, $data);

        return response()->json(['data' => $this->present($request, $portfolio)]);
    }

    /**
     * Company-wide members see every portfolio; others only those assigned to them.
     *
     * @return Builder<Portfolio>
     */
    private function visible(Request $request): Builder
    {
        $query = Portfolio::query();
        if (in_array(Permissions::PROPERTIES_ALL, (array) $request->attributes->get('permissions'), true)) {
            return $query;
        }
        /** @var Membership $member */
        $member = $request->attributes->get('membership');

        return $query->whereIn('portfolios.id', DB::table('membership_scopes')->select('portfolio_id')
            ->where('organisation_id', $this->context->organisationId())
            ->where('membership_id', $member->id)->whereNotNull('portfolio_id'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?string $ignore = null): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:255',
            Rule::unique('portfolios', 'name')->where('organisation_id', $this->context->organisationId())->ignore($ignore)]]);
    }

    /** @return array<string, mixed> */
    private function present(Request $request, Portfolio $portfolio): array
    {
        $ids = $this->scope->properties($request)->whereNull('archived_at')
            ->whereIn('properties.id', DB::table('portfolio_properties')->select('property_id')
                ->where('organisation_id', $this->context->organisationId())->where('portfolio_id', $portfolio->id))
            ->pluck('id');
        $units = DB::table('units')->where('organisation_id', $this->context->organisationId())
            ->whereIn('property_id', $ids)->whereNull('archived_at');

        return [
            'id' => $portfolio->id,
            'name' => $portfolio->name,
            'property_ids' => $ids->all(),
            'units_total' => (clone $units)->count(),
            'units_occupied' => (clone $units)->whereRaw('('.Occupancy::SQL.") = 'occupied'", Occupancy::bindings())->count(),
        ];
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, Portfolio $portfolio, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'portfolio', $portfolio->id, after: $after);
    }
}
