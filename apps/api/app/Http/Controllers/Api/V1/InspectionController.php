<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Access\Permissions;
use App\Support\Audit\Audit;
use App\Support\Maintenance\Work;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Scheduled inspections with a checklist. A completed one is the report and cannot be changed. */
final class InspectionController
{
    public function __construct(private readonly Work $work, private readonly Audit $audit) {}

    public function templates(): JsonResponse
    {
        return response()->json(['data' => $this->work->table('inspection_templates')->orderBy('name')->get()
            ->map(fn (\stdClass $row) => ['id' => $row->id, 'name' => $row->name, 'items' => explode("\n", (string) $row->items)])]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'items' => ['required', 'string', 'max:6000']]);
        abort_if($this->work->table('inspection_templates')->where('name', $data['name'])->exists(), 409, 'A checklist has that name already.');
        $id = $this->work->insert('inspection_templates', ['name' => $data['name'], 'items' => implode("\n", $this->lines($data['items']))]);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->work->visible($request, 'inspections', assignable: true)
            ->join('properties', 'properties.id', '=', 'inspections.property_id')
            ->orderByDesc('scheduled_on')->orderByDesc('inspections.id')->paginate(25, ['inspections.*', 'properties.name as property']);
        $page->through(fn (object $row) => $this->present($request, $row));

        return response()->json($page);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->work->visible($request, 'inspections', assignable: true)
            ->join('properties', 'properties.id', '=', 'inspections.property_id')->where('inspections.id', $id)
            ->first(['inspections.*', 'properties.name as property']);
        abort_if($row === null, 404);

        return response()->json(['data' => $this->present($request, $row) + [
            'items' => $this->work->table('inspection_items')->where('inspection_id', $id)->orderBy('position')->get()
                ->map(fn (\stdClass $item) => ['id' => $item->id, 'name' => $item->name, 'condition' => $item->condition,
                    'note' => $item->note, 'defect' => (bool) $item->defect, 'work_order_id' => $item->work_order_id]),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'], 'unit_id' => ['nullable', 'uuid'],
            'kind' => ['required', Rule::in(['move_in', 'move_out', 'routine', 'other'])],
            'scheduled_on' => ['required', 'date_format:Y-m-d'], 'assignee_id' => ['nullable', 'uuid'],
            'template_id' => ['required', 'uuid'],
        ]);
        $this->work->property($request, $data['property_id'], $data['unit_id'] ?? null);
        $template = $this->work->table('inspection_templates')->where('id', $data['template_id'])->value('items');
        abort_if($template === null, 404);
        $id = $this->work->insert('inspections', ['property_id' => $data['property_id'], 'unit_id' => $data['unit_id'] ?? null,
            'kind' => $data['kind'], 'scheduled_on' => $data['scheduled_on'],
            'assignee_id' => $this->work->assignee($data['assignee_id'] ?? null), 'status' => 'scheduled']);
        // Copied, so that editing a checklist never rewrites an old report.
        foreach (explode("\n", (string) $template) as $position => $name) {
            $this->work->insert('inspection_items', ['inspection_id' => $id, 'position' => $position, 'name' => $name]);
        }
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'inspection.scheduled', 'inspection', $id);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function recordItem(Request $request, string $id, string $itemId): JsonResponse
    {
        $data = $request->validate([
            'condition' => ['required', Rule::in(['good', 'fair', 'poor', 'na'])],
            'note' => ['nullable', 'string', 'max:500'], 'defect' => ['required', 'boolean'],
        ]);
        $this->scheduled($request, $id);
        abort_unless($this->work->table('inspection_items')->where('inspection_id', $id)->where('id', $itemId)->exists(), 404);
        $this->work->update('inspection_items', $itemId, $data);

        return response()->json(null, 204);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['summary' => ['required', 'string', 'max:4000']]);
        $this->scheduled($request, $id);
        abort_if($this->work->table('inspection_items')->where('inspection_id', $id)->whereNull('condition')->exists(), 409,
            'Record the condition of every item first.');
        $this->work->update('inspections', $id, ['status' => 'completed', 'summary' => $data['summary'], 'completed_at' => now()]);
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), 'inspection.completed', 'inspection', $id);

        return response()->json(null, 204);
    }

    /** Raises a repair from a recorded defect. */
    public function repair(Request $request, string $id, string $itemId): JsonResponse
    {
        $inspection = $this->work->find($request, 'inspections', $id);
        $item = $this->work->table('inspection_items')->where('inspection_id', $id)->where('id', $itemId)->lockForUpdate()->first();
        abort_if($item === null, 404);
        abort_unless((bool) $item->defect, 409, 'This item is not marked as a defect.');
        abort_if($item->work_order_id !== null, 409, 'A work order already exists for this defect.');
        $user = (string) $request->user()?->getAuthIdentifier();
        $order = $this->work->open(['property_id' => $inspection->property_id, 'unit_id' => $inspection->unit_id,
            'title' => mb_substr("Defect: {$item->name}", 0, 150), 'instructions' => $item->note, 'category' => 'general',
            'priority' => 'normal', 'currency' => (string) $this->work->table('properties')->where('id', $inspection->property_id)->value('currency'),
        ], $user);
        $this->work->update('inspection_items', $itemId, ['work_order_id' => $order]);
        $this->audit->record($user, 'work_order.created', 'work_order', $order);

        return response()->json(['data' => ['id' => $order]], 201);
    }

    private function scheduled(Request $request, string $id): void
    {
        $inspection = $this->work->find($request, 'inspections', $id, assignable: true);
        $this->work->mayWorkOn($request, $inspection, Permissions::INSPECTIONS_MANAGE);
        abort_unless($inspection->status === 'scheduled', 409, 'This inspection is completed and cannot be changed.');
    }

    /** @return list<string> */
    private function lines(string $text): array
    {
        $lines = array_values(array_filter(array_map(fn (string $line) => mb_substr(trim($line), 0, 150), preg_split('/\R/', $text) ?: [])));
        abort_if($lines === [] || count($lines) > 100, 422, 'A checklist needs between 1 and 100 lines.');

        return $lines;
    }

    /** @return array<string, mixed> */
    private function present(Request $request, object $row): array
    {
        /** @var \stdClass $row */
        return ['id' => $row->id, 'property' => $row->property, 'kind' => $row->kind, 'scheduled_on' => $row->scheduled_on,
            'status' => $row->status, 'summary' => $row->summary, 'mine' => $row->assignee_id === $this->work->membership($request)];
    }
}
