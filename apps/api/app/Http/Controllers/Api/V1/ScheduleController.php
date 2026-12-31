<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Audit\Audit;
use App\Support\Maintenance\Work;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Repeating maintenance. Work orders are raised from it when someone asks for those due. */
final class ScheduleController
{
    public function __construct(private readonly Work $work, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->work->visible($request, 'maintenance_schedules')
            ->join('properties', 'properties.id', '=', 'maintenance_schedules.property_id')->orderByDesc('active')->orderBy('next_on')
            ->get(['maintenance_schedules.*', 'properties.name as property'])
            ->map(fn (\stdClass $row) => ['id' => $row->id, 'property' => $row->property, 'title' => $row->title,
                'every_months' => (int) $row->every_months, 'next_on' => $row->next_on, 'active' => (bool) $row->active])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'], 'title' => ['required', 'string', 'max:150'],
            'instructions' => ['nullable', 'string', 'max:4000'], 'category' => ['required', Rule::in(Work::CATEGORIES)],
            'priority' => ['required', Rule::in(Work::PRIORITIES)], 'every_months' => ['required', 'integer', 'between:1,60'],
            'next_on' => ['required', 'date_format:Y-m-d'], 'vendor_id' => ['nullable', 'uuid'],
        ]);
        $this->work->property($request, $data['property_id'], null);
        abort_if(! empty($data['vendor_id']) && ! $this->work->table('vendors')->where('id', $data['vendor_id'])->exists(), 404);
        $id = $this->work->insert('maintenance_schedules', $data);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'schedule.added', 'maintenance_schedule', $id);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $this->work->find($request, 'maintenance_schedules', $id);
        $this->work->update('maintenance_schedules', $id, $data);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'schedule.changed', 'maintenance_schedule', $id);

        return response()->json(null, 204);
    }

    /** Raises a work order for each schedule due in the next seven days, once per due date. */
    public function run(Request $request): JsonResponse
    {
        $user = (string) $request->user()?->getAuthIdentifier();
        $horizon = now()->addDays(7)->toDateString();
        $due = $this->work->visible($request, 'maintenance_schedules')->where('active', true)->where('next_on', '<=', $horizon)
            ->lockForUpdate()->get();
        foreach ($due as $schedule) {
            $currency = (string) $this->work->table('properties')->where('id', $schedule->property_id)->value('currency');
            $this->work->open(['property_id' => $schedule->property_id, 'unit_id' => $schedule->unit_id,
                'schedule_id' => $schedule->id, 'title' => $schedule->title, 'instructions' => $schedule->instructions,
                'category' => $schedule->category, 'priority' => $schedule->priority, 'vendor_id' => $schedule->vendor_id,
                'scheduled_on' => $schedule->next_on, 'currency' => $currency], $user);
            // Missed dates are not raised one by one: the next one is in the future.
            $next = CarbonImmutable::parse($schedule->next_on);
            do {
                $next = $next->addMonthsNoOverflow((int) $schedule->every_months);
            } while ($next->toDateString() <= $horizon);
            $this->work->update('maintenance_schedules', $schedule->id, ['next_on' => $next->toDateString()]);
        }
        $this->audit->record($user, 'schedules.run', 'organisation', (string) $request->header('X-Organisation-Id'),
            after: ['created' => $due->count()]);

        return response()->json(['data' => ['created' => $due->count()]]);
    }
}
