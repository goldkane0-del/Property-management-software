<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Application;
use App\Models\Lease;
use App\Models\Unit;
use App\Support\Access\PeopleScope;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Leasing\Schedule;
use App\Support\Money\Money;
use App\Support\Signature\SignatureProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/**
 * The life of a lease: draft, active, then ended or terminated. Anything that could double-book
 * a unit locks the unit first. Leases follow property assignments.
 */
final class LeaseController
{
    private const TYPES = ['residential_fixed', 'residential_periodic', 'commercial', 'short_term'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $properties,
        private readonly PeopleScope $people,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'state' => ['nullable', Rule::in(['draft', 'current', 'expiring', 'past'])],
            'tenant_id' => ['nullable', 'uuid'],
            'property_id' => ['nullable', 'uuid'],
        ]);
        $today = now()->toDateString();
        $query = $this->visible($request)->orderByDesc('starts_on')->orderByDesc('id');
        $last = DB::raw('coalesce(terminated_on, ends_on)');
        match ($data['state'] ?? null) {
            'draft' => $query->where('status', 'draft'),
            // Includes leases signed to start later.
            'current' => $query->where('status', '<>', 'draft')
                ->where(fn (Builder $q) => $q->whereRaw('coalesce(terminated_on, ends_on) is null')->orWhere($last, '>=', $today)),
            'expiring' => $query->where('status', '<>', 'draft')
                ->where($last, '>=', $today)->where($last, '<=', now()->addDays(60)->toDateString()),
            'past' => $query->where('status', '<>', 'draft')->where($last, '<', $today),
            default => null,
        };
        if (! empty($data['property_id'])) {
            $query->where('property_id', $data['property_id']);
        }
        if (! empty($data['tenant_id'])) {
            $query->whereIn('id', DB::table('lease_tenants')->select('lease_id')
                ->where('organisation_id', $this->context->organisationId())->where('tenant_id', $data['tenant_id']));
        }
        $page = $query->paginate(25);
        $page->through(fn (Lease $lease) => $this->present($lease));

        return response()->json($page);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $lease = $this->visible($request)->findOrFail($id);
        $organisation = $this->context->organisationId();

        return response()->json(['data' => $this->present($lease) + [
            'charges' => DB::table('lease_charges')->where('organisation_id', $organisation)->where('lease_id', $lease->id)
                ->orderBy('name')->get()->map(fn (object $c) => ['name' => $c->name, 'amount' => $this->money((int) $c->amount, $lease)]),
            'amendments' => DB::table('lease_amendments')->where('organisation_id', $organisation)->where('lease_id', $lease->id)
                ->orderBy('effective_on')->orderBy('created_at')->get()->map(fn (object $a) => [
                    'effective_on' => $a->effective_on, 'ends_on' => $a->ends_on, 'note' => $a->note,
                    'rent' => $a->rent_amount === null ? null : $this->money((int) $a->rent_amount, $lease),
                ]),
            'signature' => DB::table('signature_requests')->where('organisation_id', $organisation)->where('lease_id', $lease->id)
                ->orderByDesc('created_at')->orderByDesc('id')->get(['status', 'summary', 'is_test'])
                ->map(fn (object $s) => ['status' => $s->status, 'summary' => $s->summary, 'is_test' => (bool) $s->is_test])->first(),
        ]]);
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        $lease = $this->visible($request)->findOrFail($id);
        $organisation = $this->context->organisationId();
        $charges = (int) DB::table('lease_charges')->where('organisation_id', $organisation)->where('lease_id', $id)->sum('amount');
        $changes = DB::table('lease_amendments')->where('organisation_id', $organisation)->where('lease_id', $id)
            ->whereNotNull('rent_amount')->orderBy('created_at')->pluck('rent_amount', 'effective_on')
            ->map(fn ($amount) => (int) $amount)->all();
        // A lease with no end is shown a year ahead.
        $until = max(now()->toDateString(), $lease->starts_on);
        $until = CarbonImmutable::parse($until)->addYear()->subDay()->toDateString();
        $rows = Schedule::build($lease->starts_on, $until, $lease->lastDay(), $lease->frequency, $lease->rent_amount, $charges, $changes);

        return response()->json(['data' => collect($rows)->map(fn (array $row) => [
            'due_on' => $row['due_on'], 'period_end' => $row['period_end'], 'part_period' => $row['part_period'],
            'rent' => $this->money($row['rent'], $lease), 'charges' => $this->money($row['charges'], $lease),
            'total' => $this->money($row['total'], $lease),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->terms($request);
        [$lease, $tenants, $charges] = $this->prepared($request, $data);
        $lease->save();
        $this->saveParties($lease, $tenants, $charges);
        $this->log($request, 'lease.drafted', $lease, ['unit_id' => $lease->unit_id]);

        return response()->json(['data' => $this->present($lease)], 201);
    }

    /** Only a draft can be rewritten. An active lease is changed by amendment. */
    public function update(Request $request, string $id): JsonResponse
    {
        $existing = $this->draft($request, $id);
        [$lease, $tenants, $charges] = $this->prepared($request, $this->terms($request), $existing);
        $lease->save();
        $this->clearParties($lease);
        $this->saveParties($lease, $tenants, $charges);
        $this->log($request, 'lease.updated', $lease, []);

        return response()->json(['data' => $this->present($lease)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $lease = $this->draft($request, $id);
        abort_if(DB::table('documents')->where('lease_id', $id)->exists()
            || DB::table('signature_requests')->where('lease_id', $id)->exists(), 409,
            'This draft has documents or signature requests and is kept.');
        $this->clearParties($lease);
        $lease->delete();
        $this->log($request, 'lease.deleted', $lease, ['unit_id' => $lease->unit_id]);

        return response()->json(null, 204);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        $lease = $this->draft($request, $id);
        $unit = Unit::query()->lockForUpdate()->findOrFail($lease->unit_id);
        abort_if($unit->archived_at !== null || $this->properties->find($request, $lease->property_id)->archived_at !== null,
            409, 'This unit is archived.');
        $this->free($lease, $lease->starts_on, $lease->ends_on);
        $lease->update(['status' => 'active']);
        $this->log($request, 'lease.activated', $lease, ['starts_on' => $lease->starts_on]);

        return response()->json(['data' => $this->present($lease)]);
    }

    /** Changes the rent or the end date of an active lease from a given day, keeping the history. */
    public function amend(Request $request, string $id): JsonResponse
    {
        $lease = $this->running($request, $id);
        $data = $request->validate([
            'effective_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$lease->starts_on],
            'rent_amount' => ['present', 'nullable', 'string', 'max:24'],
            'ends_on' => ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_on'],
            'note' => ['required', 'string', 'max:255'],
        ]);
        if ($data['rent_amount'] === null && $data['ends_on'] === null) {
            throw ValidationException::withMessages(['rent_amount' => 'Enter a new rent, a new end date, or both.']);
        }
        if ($lease->ends_on !== null && $data['effective_on'] > $lease->ends_on) {
            throw ValidationException::withMessages(['effective_on' => 'That is after the lease ends. Renew it instead.']);
        }
        $rent = $data['rent_amount'] === null ? null : $this->amount('rent_amount', $data['rent_amount'], $lease->currency, 1);
        if ($data['ends_on'] !== null) {
            Unit::query()->lockForUpdate()->findOrFail($lease->unit_id);
            $this->free($lease, $lease->starts_on, $data['ends_on']);
        }
        DB::table('lease_amendments')->insert([
            'id' => (string) Str::uuid7(), 'organisation_id' => $this->context->organisationId(), 'lease_id' => $lease->id,
            'effective_on' => $data['effective_on'], 'rent_amount' => $rent, 'ends_on' => $data['ends_on'], 'note' => $data['note'],
            'created_by' => (string) $request->user()?->getAuthIdentifier(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($data['ends_on'] !== null) {
            $lease->update(['ends_on' => $data['ends_on']]);
        }
        $this->log($request, 'lease.amended', $lease, $data);

        return response()->json(['data' => $this->present($lease)]);
    }

    public function terminate(Request $request, string $id): JsonResponse
    {
        $lease = $this->running($request, $id);
        $data = $request->validate([
            'terminated_on' => array_merge(['required', 'date_format:Y-m-d', 'after_or_equal:'.$lease->starts_on],
                $lease->ends_on === null ? [] : ['before_or_equal:'.$lease->ends_on]),
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $lease->update(['status' => 'terminated', 'terminated_on' => $data['terminated_on'], 'termination_reason' => $data['reason']]);
        $this->log($request, 'lease.terminated', $lease, $data);

        return response()->json(['data' => $this->present($lease)]);
    }

    /** Drafts the following lease, starting the day after this one ends, with the same people and charges. */
    public function renew(Request $request, string $id): JsonResponse
    {
        $lease = $this->running($request, $id);
        abort_if($lease->ends_on === null, 409, 'This lease has no end date, so there is nothing to renew.');
        $start = CarbonImmutable::parse($lease->ends_on)->addDay()->toDateString();
        $data = $request->validate([
            'ends_on' => ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$start],
            'rent_amount' => ['required', 'string', 'max:24'],
        ]);
        Unit::query()->lockForUpdate()->findOrFail($lease->unit_id);
        abort_if(Lease::query()->where('previous_lease_id', $lease->id)->exists(), 409, 'This lease already has a renewal.');

        $next = $lease->replicate(['terminated_on', 'termination_reason', 'application_id']);
        $next->fill([
            'previous_lease_id' => $lease->id, 'status' => 'draft', 'starts_on' => $start, 'ends_on' => $data['ends_on'],
            'rent_amount' => $this->amount('rent_amount', $data['rent_amount'], $lease->currency, 1),
        ])->save();
        $organisation = $this->context->organisationId();
        foreach (['lease_tenants', 'lease_charges'] as $table) {
            foreach (DB::table($table)->where('organisation_id', $organisation)->where('lease_id', $lease->id)->get() as $row) {
                DB::table($table)->insert(['id' => (string) Str::uuid7(), 'lease_id' => $next->id,
                    'created_at' => now(), 'updated_at' => now()] + (array) $row);
            }
        }
        $this->log($request, 'lease.renewal_drafted', $lease, ['renewal_id' => $next->id]);

        return response()->json(['data' => $this->present($next)], 201);
    }

    /** Runs outside the request transaction: a provider is never called with one open. */
    public function requestSignature(Request $request, string $id): JsonResponse
    {
        $provider = app(SignatureProvider::class);
        abort_if($provider->isTest() && app()->isProduction(), 503, 'Electronic signature is not set up.');
        $organisation = (string) $request->header('X-Organisation-Id');
        $signers = $this->context->run($organisation, function () use ($request, $id) {
            $lease = $this->visible($request)->findOrFail($id);

            return array_values(array_map(fn (array $t) => $t['name'], $this->tenantsOf($lease)));
        });
        $result = $provider->request($id, $signers);

        return $this->context->run($organisation, function () use ($request, $id, $provider, $result) {
            $lease = $this->visible($request)->findOrFail($id);
            DB::table('signature_requests')->insert($result + [
                'id' => (string) Str::uuid7(), 'organisation_id' => $this->context->organisationId(), 'lease_id' => $lease->id,
                'provider' => $provider->name(), 'is_test' => $provider->isTest(),
                'requested_by' => (string) $request->user()?->getAuthIdentifier(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->log($request, 'lease.signature_requested', $lease, ['provider' => $provider->name()]);

            return response()->json(['data' => $this->present($lease)], 201);
        });
    }

    /** @return Builder<Lease> */
    private function visible(Request $request): Builder
    {
        return Lease::query()->whereIn('property_id', $this->properties->properties($request)->select('properties.id'));
    }

    private function draft(Request $request, string $id): Lease
    {
        $lease = $this->visible($request)->lockForUpdate()->findOrFail($id);
        abort_unless($lease->status === 'draft', 409, 'Only a draft can be changed this way.');

        return $lease;
    }

    private function running(Request $request, string $id): Lease
    {
        $lease = $this->visible($request)->lockForUpdate()->findOrFail($id);
        abort_unless($lease->status === 'active', 409, 'Only an active lease can be changed this way.');

        return $lease;
    }

    /** No two leases that have been activated may cover the same day of a unit. */
    private function free(Lease $lease, string $from, ?string $to): void
    {
        $clash = Lease::query()->where('unit_id', $lease->unit_id)->where('id', '<>', $lease->id)->where('status', '<>', 'draft')
            ->whereRaw("coalesce(terminated_on, ends_on, 'infinity') >= ?", [$from])
            ->when($to !== null, fn (Builder $q) => $q->where('starts_on', '<=', $to))->first();
        if ($clash !== null) {
            throw ValidationException::withMessages(['starts_on' => "Another lease covers this unit from {$clash->starts_on}."]);
        }
    }

    /** @return array<string, mixed> */
    private function terms(Request $request): array
    {
        $organisation = $this->context->organisationId();

        return $request->validate([
            'unit_id' => ['bail', 'required', 'uuid', Rule::exists('units', 'id')->where('organisation_id', $organisation)],
            'application_id' => ['nullable', 'uuid'],
            'type' => ['required', Rule::in(self::TYPES)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['present', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'rent_amount' => ['required', 'string', 'max:24'],
            'frequency' => ['required', Rule::in(['weekly', 'monthly', 'quarterly', 'yearly'])],
            'deposit_amount' => ['present', 'nullable', 'string', 'max:24'],
            'deposit_holder' => ['required', Rule::in(['manager', 'owner', 'scheme'])],
            'late_fee_type' => ['required', Rule::in(['none', 'flat', 'percent'])],
            'late_fee' => ['present', 'nullable', 'string', 'max:24'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:90'],
            'tenant_ids' => ['required', 'array', 'min:1', 'max:10'],
            'tenant_ids.*' => ['uuid', 'distinct'],
            'charges' => ['present', 'array', 'max:20'],
            'charges.*.name' => ['required', 'string', 'max:100'],
            'charges.*.amount' => ['required', 'string', 'max:24'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{Lease, list<string>, list<array{name: string, amount: int}>}
     */
    private function prepared(Request $request, array $data, ?Lease $lease = null): array
    {
        $unit = Unit::query()->whereNull('archived_at')->findOrFail($data['unit_id']);
        $property = $this->properties->find($request, $unit->property_id);
        abort_if($property->archived_at !== null, 409, 'Restore this property before changing it.');
        $tenants = array_values($data['tenant_ids']);
        foreach ($tenants as $tenant) {
            $this->people->tenants($request)->findOrFail($tenant);
        }
        if (! empty($data['application_id'])) {
            $approved = Application::query()->where('unit_id', $unit->id)->where('status', 'approved')
                ->whereIn('tenant_id', $tenants)->whereKey($data['application_id'])->exists();
            if (! $approved) {
                throw ValidationException::withMessages(['application_id' => 'The application must be approved, for this unit and tenant.']);
            }
        }
        $currency = $property->currency;
        $type = $data['late_fee_type'];
        if ($type !== 'none' && ($data['late_fee'] ?? null) === null) {
            throw ValidationException::withMessages(['late_fee' => 'Enter the late fee.']);
        }
        if ($type === 'percent' && preg_match('/^\d{1,2}(\.\d{1,2})?$/', (string) $data['late_fee']) !== 1) {
            throw ValidationException::withMessages(['late_fee' => 'Enter a percentage below 100.']);
        }
        $charges = array_values(array_map(fn (array $c) => [
            'name' => (string) $c['name'], 'amount' => $this->amount('charges', (string) $c['amount'], $currency, 1),
        ], $data['charges']));

        $lease ??= new Lease(['status' => 'draft']);
        $lease->fill([
            'property_id' => $property->id, 'unit_id' => $unit->id, 'application_id' => $data['application_id'] ?? null,
            'type' => $data['type'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
            'rent_amount' => $this->amount('rent_amount', $data['rent_amount'], $currency, 1), 'currency' => $currency,
            'frequency' => $data['frequency'],
            'deposit_amount' => $this->amount('deposit_amount', $data['deposit_amount'] ?? '0', $currency, 0),
            'deposit_holder' => $data['deposit_holder'], 'late_fee_type' => $type,
            'late_fee_amount' => $type === 'flat' ? $this->amount('late_fee', (string) $data['late_fee'], $currency, 1) : null,
            'late_fee_bps' => $type === 'percent' ? (int) round((float) $data['late_fee'] * 100) : null,
            'grace_days' => (int) $data['grace_days'],
        ]);

        return [$lease, $tenants, $charges];
    }

    private function amount(string $field, string $value, string $currency, int $least): int
    {
        try {
            $amount = Money::parse($value, $currency)->amount;
        } catch (InvalidArgumentException|OverflowException) {
            $amount = -1;
        }
        if ($amount < $least) {
            throw ValidationException::withMessages([$field => "Enter an amount in {$currency}".($least > 0 ? ' above zero.' : '.')]);
        }

        return $amount;
    }

    /**
     * @param  list<string>  $tenants  The first is the primary tenant.
     * @param  list<array{name: string, amount: int}>  $charges
     */
    private function saveParties(Lease $lease, array $tenants, array $charges): void
    {
        $row = fn (): array => ['id' => (string) Str::uuid7(), 'organisation_id' => $this->context->organisationId(),
            'lease_id' => $lease->id, 'created_at' => now(), 'updated_at' => now()];
        foreach ($tenants as $index => $tenant) {
            DB::table('lease_tenants')->insert($row() + ['tenant_id' => $tenant, 'is_primary' => $index === 0]);
        }
        foreach ($charges as $charge) {
            DB::table('lease_charges')->insert($row() + $charge);
        }
    }

    private function clearParties(Lease $lease): void
    {
        foreach (['lease_tenants', 'lease_charges'] as $table) {
            DB::table($table)->where('organisation_id', $this->context->organisationId())->where('lease_id', $lease->id)->delete();
        }
    }

    /** @return list<array{id: string, name: string, is_primary: bool}> */
    private function tenantsOf(Lease $lease): array
    {
        return array_values(DB::table('lease_tenants as lt')->join('tenants as t', 't.id', '=', 'lt.tenant_id')
            ->join('parties as p', 'p.id', '=', 't.party_id')
            ->where('lt.organisation_id', $this->context->organisationId())->where('lt.lease_id', $lease->id)
            ->orderByDesc('lt.is_primary')->orderBy('p.name')->get(['t.id', 'p.name', 'lt.is_primary'])
            ->map(fn (object $t) => ['id' => (string) $t->id, 'name' => (string) $t->name, 'is_primary' => (bool) $t->is_primary])->all());
    }

    /** @return array{amount: int, currency: string} */
    private function money(int $amount, Lease $lease): array
    {
        return ['amount' => $amount, 'currency' => $lease->currency];
    }

    /** @return array<string, mixed> */
    private function present(Lease $lease): array
    {
        $names = DB::table('units as u')->join('properties as p', 'p.id', '=', 'u.property_id')
            ->where('u.organisation_id', $this->context->organisationId())->where('u.id', $lease->unit_id)
            ->first(['u.number', 'p.name']);
        $day = fn (?string $value) => $value === null ? null : substr($value, 0, 10);
        $last = $day($lease->lastDay());
        $today = now()->toDateString();

        return [
            'id' => $lease->id, 'property_id' => $lease->property_id, 'unit_id' => $lease->unit_id,
            'property_name' => (string) ($names->name ?? ''), 'unit_number' => (string) ($names->number ?? ''),
            'previous_lease_id' => $lease->previous_lease_id, 'type' => $lease->type,
            // What the calendar makes of the stored status.
            'state' => match (true) {
                $lease->status === 'draft' => 'draft',
                $last !== null && $last < $today => $lease->status === 'terminated' ? 'terminated' : 'ended',
                $day($lease->starts_on) > $today => 'upcoming',
                $lease->status === 'terminated' => 'ending',
                default => 'active',
            },
            'starts_on' => $day($lease->starts_on), 'ends_on' => $day($lease->ends_on),
            'terminated_on' => $day($lease->terminated_on), 'termination_reason' => $lease->termination_reason,
            'rent' => $this->money($lease->rent_amount, $lease), 'frequency' => $lease->frequency,
            'deposit' => $this->money($lease->deposit_amount, $lease), 'deposit_holder' => $lease->deposit_holder,
            'late_fee_type' => $lease->late_fee_type,
            'late_fee' => $lease->late_fee_amount === null ? null : $this->money($lease->late_fee_amount, $lease),
            'late_fee_bps' => $lease->late_fee_bps, 'grace_days' => $lease->grace_days,
            'tenants' => $this->tenantsOf($lease),
        ];
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, Lease $lease, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'lease', $lease->id, after: $after);
    }
}
