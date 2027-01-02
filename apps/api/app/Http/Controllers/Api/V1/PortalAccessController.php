<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Access\PeopleScope;
use App\Support\Audit\Audit;
use App\Support\Portal\PortalInvitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Staff decide which tenants and owners may sign in, and what an owner may see and approve. */
final class PortalAccessController
{
    public function __construct(
        private readonly PortalInvitations $portals,
        private readonly PeopleScope $people,
        private readonly Audit $audit,
    ) {}

    public function show(Request $request, string $id): JsonResponse
    {
        $column = $this->subject($request, $id);
        $invitation = $this->portals->table('portal_invitations')->where($column, $id)
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->first();

        return response()->json(['data' => [
            'accounts' => $this->portals->table('portal_accounts')->join('users', 'users.id', '=', 'portal_accounts.user_id')
                ->where($column, $id)->orderBy('users.email')
                ->get(['portal_accounts.*', 'users.email'])
                ->map(fn (\stdClass $row) => ['id' => $row->id, 'email' => $row->email, 'status' => $row->status,
                    'sees_tenants' => (bool) $row->sees_tenants, 'can_approve' => (bool) $row->can_approve]),
            'invitation' => $invitation === null ? null : ['email' => $invitation->email, 'expires_at' => $invitation->expires_at],
        ]]);
    }

    public function invite(Request $request, string $id): JsonResponse
    {
        $column = $this->subject($request, $id);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'sees_tenants' => ['sometimes', 'boolean'], 'can_approve' => ['sometimes', 'boolean'],
        ]);
        $owner = $column === 'owner_id';
        $this->portals->invite($column, $id, $data['email'], [
            'sees_tenants' => $owner && ($data['sees_tenants'] ?? false),
            'can_approve' => $owner && ($data['can_approve'] ?? false),
        ], (string) $request->user()?->getAuthIdentifier());

        return response()->json(null, 201);
    }

    /** Suspends or restores one person's access. */
    public function update(Request $request, string $id, string $accountId): JsonResponse
    {
        $column = $this->subject($request, $id);
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])]]);
        $changed = $this->portals->table('portal_accounts')->where('id', $accountId)->where($column, $id)
            ->update($data + ['updated_at' => now()]);
        abort_if($changed === 0, 404);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'portal.'.$data['status'], 'portal_account', $accountId);

        return response()->json(null, 204);
    }

    /** The column for the kind of person the route is about: /api/v1/{owners|tenants}/{id}. */
    private function subject(Request $request, string $id): string
    {
        if ($request->segment(3) === 'owners') {
            $this->people->owners($request)->findOrFail($id);

            return 'owner_id';
        }
        $this->people->tenants($request)->findOrFail($id);

        return 'tenant_id';
    }
}
