<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Membership;
use App\Models\Organisation;
use App\Support\Access\AccessControl;
use App\Support\Access\Permissions;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Security\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class StaffController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AccessControl $access,
        private readonly Audit $audit,
    ) {}

    public function index(): JsonResponse
    {
        $page = DB::table('memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'm.branch_id')
            ->where('m.organisation_id', $this->context->organisationId())
            ->orderBy('u.name')
            ->paginate(25, ['m.id', 'u.name', 'u.email', 'm.status', 'm.job_title', 'm.phone', 'm.branch_id', 'b.name as branch_name']);

        $page->through(fn (object $row) => (array) $row + ['roles' => $this->access->rolesOf($row->id)] + [
            'property_ids' => $this->scopesOf($row->id, 'property_id'),
            'portfolio_ids' => $this->scopesOf($row->id, 'portfolio_id'),
        ]);

        return response()->json($page);
    }

    /** The short lists that pickers need: every member and every open branch. */
    public function directory(Request $request): JsonResponse
    {
        // Names of every property and portfolio are only for those who can see them all.
        $all = in_array(Permissions::PROPERTIES_ALL, (array) $request->attributes->get('permissions'), true);
        $organisation = $this->context->organisationId();

        return response()->json(['data' => [
            'members' => DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.organisation_id', $organisation)->orderBy('u.name')->get(['m.id', 'u.name']),
            'branches' => DB::table('branches')->where('organisation_id', $organisation)
                ->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'properties' => $all ? DB::table('properties')->where('organisation_id', $organisation)
                ->whereNull('archived_at')->orderBy('name')->get(['id', 'name']) : [],
            'portfolios' => $all ? DB::table('portfolios')->where('organisation_id', $organisation)
                ->orderBy('name')->get(['id', 'name']) : [],
        ]]);
    }

    public function updateProfile(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'job_title' => ['present', 'nullable', 'string', 'max:100'],
            'phone' => ['present', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{5,}$/'],
            'branch_id' => ['bail', 'present', 'nullable', 'uuid',
                Rule::exists('branches', 'id')->where('organisation_id', $this->context->organisationId())->whereNull('archived_at')],
        ]);

        $membership = $this->lockedMember($id);
        $roles = $this->access->rolesOf($membership->id);
        $this->guardOwnership($request, $roles, []);
        $this->guardEscalation($request, $roles);
        $before = $membership->only(['job_title', 'phone', 'branch_id']);
        $membership->update($data);
        $this->record($request, 'staff.profile_changed', $membership, $before, $data);

        return response()->json(['data' => ['id' => $membership->id] + $data]);
    }

    /** Replaces what the member is assigned to. Only someone who sees everything may assign. */
    public function setScopes(Request $request, string $id): JsonResponse
    {
        abort_unless(in_array(Permissions::PROPERTIES_ALL, (array) $request->attributes->get('permissions'), true), 403);
        $organisation = $this->context->organisationId();
        $data = $request->validate([
            'property_ids' => ['present', 'array'],
            'property_ids.*' => ['bail', 'uuid', 'distinct', Rule::exists('properties', 'id')->where('organisation_id', $organisation)],
            'portfolio_ids' => ['present', 'array'],
            'portfolio_ids.*' => ['bail', 'uuid', 'distinct', Rule::exists('portfolios', 'id')->where('organisation_id', $organisation)],
        ]);

        $membership = $this->lockedMember($id);
        $before = [
            'property_ids' => $this->scopesOf($membership->id, 'property_id'),
            'portfolio_ids' => $this->scopesOf($membership->id, 'portfolio_id'),
        ];
        DB::table('membership_scopes')->where('organisation_id', $organisation)->where('membership_id', $membership->id)->delete();
        foreach (['property_id' => $data['property_ids'], 'portfolio_id' => $data['portfolio_ids']] as $column => $targets) {
            foreach ($targets as $target) {
                DB::table('membership_scopes')->insert([
                    'id' => (string) Str::uuid7(), 'organisation_id' => $organisation, 'membership_id' => $membership->id,
                    $column => $target, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $this->record($request, 'staff.scopes_changed', $membership, $before, $data);

        return response()->json(null, 204);
    }

    /** @return list<string> */
    private function scopesOf(string $membershipId, string $column): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('membership_scopes')->where('organisation_id', $this->context->organisationId())
            ->where('membership_id', $membershipId)->whereNotNull($column)->orderBy($column)->pluck($column)->all();

        return $ids;
    }

    /** Ends the member's current sessions in this company. They can sign in again. */
    public function signOut(Request $request, string $id): JsonResponse
    {
        $membership = $this->lockedMember($id);
        $roles = $this->access->rolesOf($membership->id);
        $this->guardOwnership($request, $roles, []);
        $this->guardEscalation($request, $roles);
        $membership->update(['sessions_revoked_at' => Sessions::now()]);
        $this->record($request, 'staff.signed_out', $membership, [], []);

        return response()->json(null, 204);
    }

    public function setRoles(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'key')->where('organisation_id', $this->context->organisationId())],
        ]);
        /** @var list<string> $roles */
        $roles = array_values($data['roles']);

        $membership = $this->lockedMember($id);
        $before = $this->access->rolesOf($membership->id);
        $this->guardOwnership($request, $before, $roles);
        $this->guardEscalation($request, [...$before, ...$roles]);
        $this->access->setRoles($membership, $roles);
        $this->requireAnOwner();
        $this->record($request, 'staff.roles_changed', $membership, ['roles' => $before], ['roles' => $roles]);

        return response()->json(['data' => ['id' => $membership->id, 'roles' => $this->access->rolesOf($membership->id)]]);
    }

    public function setStatus(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])]]);

        $membership = $this->lockedMember($id);
        $roles = $this->access->rolesOf($membership->id);
        $this->guardOwnership($request, $roles, []);
        $this->guardEscalation($request, $roles);
        $before = ['status' => $membership->status];
        $membership->update($data);
        $this->requireAnOwner();
        $this->record($request, 'staff.status_changed', $membership, $before, $data);

        return response()->json(['data' => ['id' => $membership->id, 'status' => $membership->status]]);
    }

    public function activity(): JsonResponse
    {
        return response()->json(
            DB::table('audit_logs as a')
                ->join('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.organisation_id', $this->context->organisationId())
                ->orderByDesc('a.created_at')->orderByDesc('a.id')
                ->paginate(25, ['a.id', 'a.user_id', 'u.name as user_name', 'a.action', 'a.subject_type', 'a.subject_id', 'a.before', 'a.after', 'a.created_at']),
        );
    }

    /** Changes to ownership are serialised, so two requests cannot remove the last two owners. */
    private function lockedMember(string $id): Membership
    {
        Organisation::query()->lockForUpdate()->findOrFail($this->context->organisationId());

        return Membership::query()->findOrFail($id);
    }

    /**
     * Only an owner may grant ownership or change an owner.
     *
     * @param  list<string>  $current
     * @param  list<string>  $next
     */
    private function guardOwnership(Request $request, array $current, array $next): void
    {
        /** @var Membership $actor */
        $actor = $request->attributes->get('membership');

        if (in_array(Permissions::OWNER_ROLE, [...$current, ...$next], true)) {
            abort_unless(in_array(Permissions::OWNER_ROLE, $this->access->rolesOf($actor->id), true), 403);
        }
    }

    /**
     * Nobody may give, or act on, more access than they hold themselves.
     *
     * @param  list<string>  $roles
     */
    private function guardEscalation(Request $request, array $roles): void
    {
        $held = (array) $request->attributes->get('permissions');
        abort_if(array_diff($this->access->permissionsForRoles($roles), $held) !== [], 403);
    }

    private function requireAnOwner(): void
    {
        // A conflict response rolls the whole request back.
        abort_if($this->access->activeOwnerCount() === 0, 409);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function record(Request $request, string $action, Membership $member, array $before, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'membership', $member->id, $before, $after);
    }
}
