<?php

namespace App\Support\Access;

use App\Models\Owner;
use App\Models\Tenant;
use App\Support\Database\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which owners and tenants the signed-in member may see. Those limited to assigned properties
 * see the people connected to them, and tenants they added themselves.
 */
final class PeopleScope
{
    public function __construct(private readonly TenantContext $context, private readonly PropertyScope $properties) {}

    /** @return Builder<Owner> */
    public function owners(Request $request): Builder
    {
        $query = Owner::query();
        if ($this->everything($request)) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($request) {
            foreach (['ownerships', 'management_agreements', 'head_leases'] as $table) {
                $inner->orWhereIn('owners.id', $this->inScope($request, $table)->select('owner_id'));
            }
        });
    }

    /** @return Builder<Tenant> */
    public function tenants(Request $request): Builder
    {
        $query = Tenant::query();
        if ($this->everything($request)) {
            return $query;
        }

        return $query->where(fn (Builder $inner) => $inner
            ->where('tenants.created_by', (string) $request->user()?->getAuthIdentifier())
            ->orWhereIn('tenants.id', $this->inScope($request, 'applications')->select('tenant_id')));
    }

    private function inScope(Request $request, string $table): \Illuminate\Database\Query\Builder
    {
        return DB::table($table)->where('organisation_id', $this->context->organisationId())
            ->whereIn('property_id', $this->properties->properties($request)->select('properties.id'));
    }

    private function everything(Request $request): bool
    {
        return in_array(Permissions::PROPERTIES_ALL, (array) $request->attributes->get('permissions'), true);
    }
}
