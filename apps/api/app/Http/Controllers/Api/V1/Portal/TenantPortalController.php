<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Models\Lease;
use App\Support\Audit\Audit;
use App\Support\Billing\Billing;
use App\Support\Database\TenantContext;
use App\Support\Gateways\Checkouts;
use App\Support\Maintenance\Work;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * What a tenant sees and does. Everything starts from the leases they are named on: any other
 * lease is reported as not found.
 */
final class TenantPortalController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Billing $billing,
        private readonly Work $work,
        private readonly Checkouts $checkouts,
        private readonly Audit $audit,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $profile = $this->billing->table('tenants')->join('parties', 'parties.id', '=', 'tenants.party_id')
            ->whereIn('tenants.id', $this->tenants($request))->orderBy('parties.name')
            ->get(['parties.name', 'parties.email', 'parties.phone', 'parties.address']);
        $leases = $this->leases($request)->orderByDesc('starts_on')->get()->map(function (Lease $lease) {
            $owed = 0;
            foreach ($this->billing->table('invoices')->where('lease_id', $lease->id)->pluck('id') as $invoice) {
                $owed += $this->billing->outstanding((string) $invoice);
            }
            $credit = 0;
            foreach ($this->billing->livePayments($lease->id)->pluck('id') as $payment) {
                $credit += $this->billing->unused((string) $payment);
            }
            $money = fn (int $amount) => ['amount' => $amount, 'currency' => $lease->currency];

            return [
                'id' => $lease->id,
                'property' => (string) $this->billing->table('properties')->where('id', $lease->property_id)->value('name'),
                'unit' => (string) $this->billing->table('units')->where('id', $lease->unit_id)->value('number'),
                'status' => $lease->status, 'starts_on' => substr((string) $lease->starts_on, 0, 10),
                'ends_on' => $lease->ends_on === null ? null : substr((string) $lease->ends_on, 0, 10),
                'rent' => $money((int) $lease->rent_amount), 'frequency' => $lease->frequency,
                'deposit' => $money((int) $lease->deposit_amount), 'deposit_held' => $money($this->billing->depositHeld($lease->id)),
                'outstanding' => $money($owed), 'credit' => $money($credit),
                'can_pay_online' => $this->gatewayFor($lease) !== null,
            ];
        });

        return response()->json(['data' => ['profile' => $profile, 'leases' => $leases]]);
    }

    /** Invoices and receipts of one lease. */
    public function account(Request $request, string $id): JsonResponse
    {
        $lease = $this->leases($request)->findOrFail($id);
        $money = fn (int $amount) => ['amount' => $amount, 'currency' => $lease->currency];
        $today = now()->toDateString();

        return response()->json(['data' => [
            'invoices' => $this->billing->table('invoices')->where('lease_id', $id)->orderByDesc('due_on')->orderByDesc('number')
                ->get()->map(function (\stdClass $invoice) use ($money, $today) {
                    $outstanding = $this->billing->outstanding($invoice->id);

                    return ['id' => $invoice->id, 'number' => $this->billing->label('INV', $invoice->number),
                        'due_on' => $invoice->due_on, 'amount' => $money((int) $invoice->amount), 'outstanding' => $money($outstanding),
                        'status' => $outstanding === 0 ? 'settled' : ($invoice->due_on < $today ? 'overdue' : 'open'),
                        'description' => $this->billing->table('invoice_lines')->where('invoice_id', $invoice->id)
                            ->orderBy('id')->pluck('description')->implode(', ')];
                }),
            // A reversed receipt is not a receipt any more.
            'payments' => $this->billing->livePayments($id)->orderByDesc('received_on')->orderByDesc('number')->get()
                ->map(fn (\stdClass $payment) => ['id' => $payment->id, 'number' => $this->billing->label('RCT', $payment->number),
                    'received_on' => $payment->received_on, 'method' => $payment->method, 'reference' => $payment->reference,
                    'amount' => $money((int) $payment->amount)]),
            'checkouts' => $this->billing->table('checkouts')->where('lease_id', $id)->orderByDesc('created_at')->limit(5)->get()
                ->map(fn (\stdClass $c) => ['id' => $c->id, 'status' => $c->status, 'url' => $c->status === 'open' ? $c->url : null,
                    'amount' => $money((int) $c->amount)]),
        ]]);
    }

    public function requests(Request $request): JsonResponse
    {
        $rows = $this->billing->table('maintenance_requests')->whereIn('tenant_id', $this->tenants($request))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (\stdClass $row) => [
            'id' => $row->id, 'title' => $row->title, 'description' => $row->description, 'category' => $row->category,
            'priority' => $row->priority, 'status' => $row->status, 'reported_at' => $row->created_at,
            // When someone is due, without saying who or what it costs.
            'visit_on' => $this->billing->table('work_orders')->where('request_id', $row->id)
                ->whereNotIn('status', ['completed', 'cancelled'])->min('scheduled_on'),
        ])]);
    }

    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lease_id' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:4000'], 'category' => ['required', Rule::in(Work::CATEGORIES)],
            'priority' => ['required', Rule::in(Work::PRIORITIES)],
        ]);
        $lease = $this->leases($request)->findOrFail($data['lease_id']);
        abort_unless($lease->status === 'active', 409, 'Problems can be reported on a current lease only.');
        $tenant = $this->billing->table('lease_tenants')->where('lease_id', $lease->id)
            ->whereIn('tenant_id', $this->tenants($request))->value('tenant_id');
        $user = (string) $request->user()?->getAuthIdentifier();
        unset($data['lease_id']);
        $id = $this->work->insert('maintenance_requests', $data + [
            'property_id' => $lease->property_id, 'unit_id' => $lease->unit_id, 'tenant_id' => $tenant,
            'status' => 'open', 'created_by' => $user,
        ]);
        $this->audit->record($user, 'maintenance.reported', 'maintenance_request', $id);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    /** A payment link for the tenant's own lease. Runs outside a transaction: it calls the provider. */
    public function pay(Request $request): JsonResponse
    {
        $data = $request->validate(['lease_id' => ['required', 'uuid'], 'amount' => ['required', 'string', 'max:24']]);
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'An Idempotency-Key header holding a UUID is required.');
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $email = (string) $request->user()?->getAttribute('email');

        $account = $this->context->run($organisation, function () use ($request, $data) {
            return $this->gatewayFor($this->leases($request)->findOrFail($data['lease_id']));
        }, userId: $user);
        abort_if($account === null, 409, 'Online payment is not available for this lease.');

        $id = $this->checkouts->create($organisation, $user, $key, hash('sha256', (string) json_encode($data)),
            $data + ['gateway_account_id' => $account, 'email' => $email],
            fn () => $this->leases($request)->findOrFail($data['lease_id']));

        return response()->json(['data' => $this->context->run($organisation, function () use ($id) {
            $row = $this->billing->table('checkouts')->where('id', $id)->first() ?? abort(404);

            return ['id' => $row->id, 'url' => $row->status === 'open' ? $row->url : null, 'status' => $row->status];
        }, userId: $user)], 201);
    }

    /** Asks the provider whether a payment arrived. Runs outside a transaction. */
    public function check(Request $request, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->context->run($organisation, function () use ($request, $id) {
            $lease = $this->billing->table('checkouts')->where('id', $id)->value('lease_id');
            abort_if($lease === null, 404);
            $this->leases($request)->findOrFail($lease);
        }, userId: $user);
        try {
            $status = $this->checkouts->settle($organisation, $id);
        } catch (RequestException|ConnectionException $error) {
            report($error);
            abort(502, 'The payment provider could not be reached.');
        }

        return response()->json(['data' => ['status' => $status]]);
    }

    /** @return list<string> */
    private function tenants(Request $request): array
    {
        /** @var list<string> */
        return $request->attributes->get('portal_ids');
    }

    /** @return Builder<Lease> */
    private function leases(Request $request): Builder
    {
        return Lease::query()->where('status', '<>', 'draft')->whereIn('id', $this->billing->table('lease_tenants')
            ->select('lease_id')->whereIn('tenant_id', $this->tenants($request)));
    }

    /** The provider account that can take this lease's payments, preferring a live one. */
    private function gatewayFor(Lease $lease): ?string
    {
        $books = $this->billing->books($lease);
        if ($lease->status === 'draft' || is_string($books)
            || ! $this->billing->hasRate($books, $lease->currency, now()->toDateString())) {
            return null;
        }
        $accounts = $this->billing->table('gateway_accounts')->where('books_id', $books->id)->where('ready', true)
            ->orderBy('mode')->orderBy('provider')->get(['id', 'provider']);
        foreach ($accounts as $account) {
            if ($this->checkouts->gateway((string) $account->provider)->supports($lease->currency)) {
                return (string) $account->id;
            }
        }

        return null;
    }
}
