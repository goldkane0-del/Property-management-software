<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Application;
use App\Models\Party;
use App\Models\Unit;
use App\Support\Access\PeopleScope;
use App\Support\Access\PropertyScope;
use App\Support\Audit\Audit;
use App\Support\Database\TenantContext;
use App\Support\Money\Money;
use App\Support\Screening\ScreeningProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/** Applications to rent a unit. They follow property assignments. */
final class ApplicationController
{
    private const OPEN = ['submitted', 'under_review'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly PropertyScope $properties,
        private readonly PeopleScope $people,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'approved', 'declined', 'withdrawn'])],
            'tenant_id' => ['nullable', 'uuid'],
        ]);
        $query = $this->visible($request)->orderByDesc('applications.created_at')->orderByDesc('applications.id');
        if (! empty($data['status'])) {
            $query->whereIn('applications.status', $data['status'] === 'open' ? self::OPEN : [$data['status']]);
        }
        if (! empty($data['tenant_id'])) {
            $query->where('applications.tenant_id', $data['tenant_id']);
        }
        $page = $query->paginate(25);
        $page->through(fn (Application $application) => $this->present($application));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $organisation = $this->context->organisationId();
        $data = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'unit_id' => ['bail', 'required', 'uuid', Rule::exists('units', 'id')->where('organisation_id', $organisation)],
            'desired_start' => ['present', 'nullable', 'date_format:Y-m-d'],
            'monthly_income' => ['present', 'nullable', 'string', 'max:24'],
            'employer' => ['present', 'nullable', 'string', 'max:255'],
            'message' => ['present', 'nullable', 'string', 'max:2000'],
        ]);
        $this->people->tenants($request)->findOrFail($data['tenant_id']);
        $unit = Unit::query()->findOrFail($data['unit_id']);
        $property = $this->properties->find($request, $unit->property_id);
        abort_if($property->archived_at !== null || $unit->archived_at !== null, 409, 'This unit is archived.');
        // Held so the same application cannot be recorded twice at once.
        Unit::query()->lockForUpdate()->findOrFail($unit->id);
        if (Application::query()->where('unit_id', $unit->id)->where('tenant_id', $data['tenant_id'])
            ->whereIn('status', self::OPEN)->exists()) {
            throw ValidationException::withMessages(['unit_id' => 'This person already has an open application for this unit.']);
        }

        $income = null;
        if ($data['monthly_income'] !== null) {
            try {
                $income = Money::parse($data['monthly_income'], $property->currency)->amount;
            } catch (InvalidArgumentException|OverflowException) {
                $income = -1;
            }
            if ($income < 0) {
                throw ValidationException::withMessages(['monthly_income' => "Enter an amount in {$property->currency}."]);
            }
        }
        $application = Application::create([
            'monthly_income' => $income, 'property_id' => $property->id, 'currency' => $property->currency,
            'status' => 'submitted',
        ] + $data);
        $this->log($request, 'application.submitted', $application, ['unit_id' => $unit->id]);

        return response()->json(['data' => $this->present($application)], 201);
    }

    /** Moves an application on. Every change of status needs the right to decide. */
    public function decide(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['under_review', 'approved', 'declined', 'withdrawn'])],
            'note' => ['present', 'nullable', 'string', 'max:2000'],
        ]);
        $application = $this->visible($request)->lockForUpdate()->findOrFail($id);
        abort_unless(in_array($application->status, self::OPEN, true), 409, 'This application is closed.');
        abort_if($application->status === $data['status'], 409, 'The application already has that status.');

        $before = ['status' => $application->status];
        $closing = $data['status'] !== 'under_review';
        $application->update([
            'status' => $data['status'],
            'decision_note' => $data['note'],
            'decided_by' => $closing ? (string) $request->user()?->getAuthIdentifier() : null,
            'decided_at' => $closing ? now() : null,
        ]);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'application.'.$data['status'],
            'application', $application->id, $before, ['status' => $data['status']]);

        return response()->json(['data' => $this->present($application)]);
    }

    /** Runs outside the request transaction: a provider is never called with one open. */
    public function screen(Request $request, string $id): JsonResponse
    {
        $request->validate(['consent' => ['accepted']]);
        $provider = app(ScreeningProvider::class);
        abort_if($provider->isTest() && app()->isProduction(), 503, 'Tenant screening is not set up.');
        $organisation = (string) $request->header('X-Organisation-Id');

        $applicant = $this->context->run($organisation, function () use ($request, $id) {
            $application = $this->visible($request)->findOrFail($id);
            abort_unless(in_array($application->status, self::OPEN, true), 409, 'This application is closed.');

            return Party::query()->findOrFail($this->people->tenants($request)
                ->findOrFail($application->tenant_id)->party_id);
        });
        $result = $provider->check($applicant->name, $applicant->email);

        return $this->context->run($organisation, function () use ($request, $id, $provider, $result) {
            $application = $this->visible($request)->findOrFail($id);
            DB::table('screening_checks')->insert([
                'id' => (string) Str::uuid7(), 'organisation_id' => $this->context->organisationId(),
                'application_id' => $application->id, 'provider' => $provider->name(), 'reference' => $result->reference,
                'status' => $result->status, 'summary' => $result->summary, 'is_test' => $provider->isTest(),
                'requested_by' => (string) $request->user()?->getAuthIdentifier(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->log($request, 'application.screened', $application, ['provider' => $provider->name()]);

            return response()->json(['data' => $this->present($application)], 201);
        });
    }

    /** @return Builder<Application> */
    private function visible(Request $request): Builder
    {
        return Application::query()->whereIn('applications.property_id',
            $this->properties->properties($request)->select('properties.id'));
    }

    /** @return array<string, mixed> */
    private function present(Application $application): array
    {
        $organisation = $this->context->organisationId();
        $names = DB::table('units as u')->join('properties as p', 'p.id', '=', 'u.property_id')
            ->where('u.organisation_id', $organisation)->where('u.id', $application->unit_id)
            ->first(['u.number', 'p.name']);
        $tenant = DB::table('tenants as t')->join('parties as p', 'p.id', '=', 't.party_id')
            ->where('t.organisation_id', $organisation)->where('t.id', $application->tenant_id)->value('p.name');
        $screening = DB::table('screening_checks')->where('organisation_id', $organisation)
            ->where('application_id', $application->id)->orderByDesc('created_at')->orderByDesc('id')->first();

        return $application->only(['id', 'property_id', 'unit_id', 'tenant_id', 'status', 'employer', 'message', 'decision_note']) + [
            'desired_start' => $application->desired_start === null ? null : substr($application->desired_start, 0, 10),
            'monthly_income' => $application->monthly_income === null ? null
                : ['amount' => (int) $application->monthly_income, 'currency' => $application->currency],
            'tenant_name' => (string) $tenant,
            'property_name' => (string) ($names->name ?? ''),
            'unit_number' => (string) ($names->number ?? ''),
            'screening' => $screening === null ? null : [
                'status' => $screening->status, 'summary' => $screening->summary, 'is_test' => (bool) $screening->is_test,
            ],
        ];
    }

    /** @param array<string, mixed> $after */
    private function log(Request $request, string $action, Application $application, array $after): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'application', $application->id, after: $after);
    }
}
