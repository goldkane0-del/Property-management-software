<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Models\Books;
use App\Support\Audit\Audit;
use App\Support\Banking\OwnerStatements;
use App\Support\Maintenance\Work;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What an owner sees. Everything starts from the properties they hold today, or have a
 * management agreement for; anything else is reported as not found.
 */
final class OwnerPortalController
{
    public function __construct(
        private readonly Work $work,
        private readonly OwnerStatements $statements,
        private readonly Audit $audit,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $today = now()->toDateString();
        $shares = $this->held($this->owners($request));
        // Names of tenants only for an owner who has been allowed to see them.
        $seesTenants = array_keys($this->held($this->allowed($request, 'sees_tenants')));

        $properties = $this->work->table('properties')->whereIn('id', array_keys($shares))->orderBy('name')->get()
            ->map(function (\stdClass $property) use ($shares, $seesTenants, $today) {
                $units = $this->work->table('units')->where('property_id', $property->id)->whereNull('archived_at')->count();
                $current = $this->work->table('leases')->where('property_id', $property->id)->where('status', '<>', 'draft')
                    ->where('starts_on', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
                    ->where(fn ($q) => $q->whereNull('terminated_on')->orWhere('terminated_on', '>=', $today));

                return [
                    'id' => $property->id, 'name' => $property->name, 'share_percent' => $shares[$property->id] / 100,
                    'units' => $units, 'occupied' => (clone $current)->distinct()->count('unit_id'),
                    'tenants' => in_array($property->id, $seesTenants, true)
                        ? $this->work->table('lease_tenants')
                            ->join('tenants', 'tenants.id', '=', 'lease_tenants.tenant_id')
                            ->join('parties', 'parties.id', '=', 'tenants.party_id')
                            ->whereIn('lease_tenants.lease_id', (clone $current)->select('id'))
                            ->orderBy('parties.name')->pluck('parties.name')->all()
                        : [],
                ];
            });

        return response()->json(['data' => ['properties' => $properties]]);
    }

    /** Income, expenses and payments to the owner, from the ledger. */
    public function statement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $sections = [];
        foreach ($this->owners($request) as $owner) {
            foreach (Books::query()->get() as $books) {
                foreach ($this->statements->sections($books, $owner, $data['from'], $data['to']) as $section) {
                    $currency = $section['closing']['currency'];
                    $amounts = array_column(array_column($section['entries'], 'amount'), 'amount');
                    $sections[] = $section + [
                        'money_in' => ['amount' => array_sum(array_filter($amounts, fn (int $a) => $a > 0)), 'currency' => $currency],
                        'money_out' => ['amount' => -array_sum(array_filter($amounts, fn (int $a) => $a < 0)), 'currency' => $currency],
                    ];
                }
            }
        }

        return response()->json(['data' => $sections]);
    }

    public function workOrders(Request $request): JsonResponse
    {
        $approvable = array_keys($this->held($this->allowed($request, 'can_approve')));
        $rows = $this->work->table('work_orders')
            ->join('properties', 'properties.id', '=', 'work_orders.property_id')
            ->whereIn('work_orders.property_id', array_keys($this->held($this->owners($request))))
            ->orderByDesc('work_orders.created_at')->orderByDesc('work_orders.id')->limit(100)
            ->get(['work_orders.*', 'properties.name as property']);

        return response()->json(['data' => $rows->map(fn (\stdClass $row) => [
            'id' => $row->id, 'property' => $row->property, 'title' => $row->title, 'status' => $row->status,
            'scheduled_on' => $row->scheduled_on, 'completed_at' => $row->completed_at,
            'estimate' => $row->estimate === null ? null : ['amount' => (int) $row->estimate, 'currency' => $row->currency],
            'can_approve' => $row->status === 'awaiting_approval' && in_array($row->property_id, $approvable, true),
        ])]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $approvable = array_keys($this->held($this->allowed($request, 'can_approve')));
        $order = $this->work->table('work_orders')->where('id', $id)
            ->whereIn('property_id', array_keys($this->held($this->owners($request))))->lockForUpdate()->first();
        abort_if($order === null, 404);
        abort_unless(in_array($order->property_id, $approvable, true), 403);
        abort_unless($order->status === 'awaiting_approval', 409, 'This work order is not waiting for approval.');
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->work->update('work_orders', $id, ['approved_amount' => $order->estimate, 'approved_by' => $user,
            'status' => $order->vendor_id !== null || $order->assignee_id !== null ? 'assigned' : 'open']);
        $this->work->event($id, 'approved', $user, $data['note'] ?? null);
        $this->audit->record($user, 'work_order.approved', 'work_order', $id);

        return response()->json(null, 204);
    }

    /** @return list<string> */
    private function owners(Request $request): array
    {
        /** @var list<string> */
        return $request->attributes->get('portal_ids');
    }

    /**
     * The owners this person acts for with a given right.
     *
     * @return list<string>
     */
    private function allowed(Request $request, string $right): array
    {
        return array_values(array_filter($this->owners($request), function (string $owner) use ($request, $right) {
            /** @var array<string, \stdClass> $accounts */
            $accounts = $request->attributes->get('portal_accounts');

            return (bool) $accounts[$owner]->{$right};
        }));
    }

    /**
     * @param  list<string>  $owners
     * @return array<string, int> Property ID to the share held, in hundredths of a percent.
     */
    private function held(array $owners): array
    {
        $today = now()->toDateString();
        $current = fn (string $table) => $this->work->table($table)->whereIn('owner_id', $owners)
            ->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->get();
        $shares = [];
        foreach ($current('management_agreements') as $row) {
            $shares[(string) $row->property_id] = 10000;
        }
        $owned = [];
        foreach ($current('ownerships') as $row) {
            $owned[(string) $row->property_id] = ($owned[(string) $row->property_id] ?? 0) + (int) $row->share_bps;
        }

        return $owned + $shares;
    }
}
