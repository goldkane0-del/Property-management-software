<?php

namespace App\Support\Access;

use App\Models\Membership;
use App\Models\Property;
use App\Support\Database\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which properties the signed-in member may work with: all of them, or those assigned to them
 * directly or through a portfolio. Anything else is reported as not found.
 */
final class PropertyScope
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return Builder<Property> */
    public function properties(Request $request): Builder
    {
        $query = Property::query();
        if (in_array(Permissions::PROPERTIES_ALL, (array) $request->attributes->get('permissions'), true)) {
            return $query;
        }

        /** @var Membership $member */
        $member = $request->attributes->get('membership');
        $organisation = $this->context->organisationId();
        $direct = DB::table('membership_scopes')->select('property_id')
            ->where('organisation_id', $organisation)->where('membership_id', $member->id)->whereNotNull('property_id');
        $throughPortfolio = DB::table('portfolio_properties as pp')
            ->join('membership_scopes as s', 's.portfolio_id', '=', 'pp.portfolio_id')
            ->select('pp.property_id')
            ->where('pp.organisation_id', $organisation)->where('s.membership_id', $member->id);

        return $query->where(fn (Builder $inner) => $inner
            ->whereIn('properties.id', $direct)->orWhereIn('properties.id', $throughPortfolio));
    }

    public function find(Request $request, string $id): Property
    {
        return $this->properties($request)->findOrFail($id);
    }
}
