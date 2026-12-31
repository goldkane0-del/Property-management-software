<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Maintenance\Work;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The figures a property manager or maintenance worker starts the day with. */
final class MaintenanceSummaryController
{
    public function __construct(private readonly Work $work) {}

    public function __invoke(Request $request): JsonResponse
    {
        $orders = fn () => $this->work->visible($request, 'work_orders', assignable: true)->whereNotIn('status', ['completed', 'cancelled']);
        $mine = $this->work->membership($request);

        return response()->json(['data' => [
            'open_requests' => $this->work->visible($request, 'maintenance_requests')->whereIn('status', ['open', 'in_progress'])->count(),
            'open_work_orders' => $orders()->count(),
            'urgent' => $orders()->where('priority', 'urgent')->count(),
            'awaiting_approval' => $orders()->where('status', 'awaiting_approval')->count(),
            'assigned_to_me' => $orders()->where('assignee_id', $mine)->count(),
            'my_inspections' => $this->work->visible($request, 'inspections', assignable: true)->where('status', 'scheduled')
                ->where('assignee_id', $mine)->count(),
        ]]);
    }
}
