<?php

namespace App\Http\Controllers\Api\V1;

use App\Mail\WorkAssigned;
use App\Models\Books;
use App\Models\Property;
use App\Support\Access\Permissions;
use App\Support\Audit\Audit;
use App\Support\Banking\Payables;
use App\Support\Maintenance\Work;
use App\Support\Money\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

/**
 * Jobs to be done: estimate, approval where the owner's limit requires it, assignment to staff
 * or a contractor, completion, and the bill that puts the cost in the books.
 */
final class WorkOrderController
{
    public function __construct(private readonly Work $work, private readonly Payables $payables, private readonly Audit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['property_id' => ['nullable', 'uuid'], 'open' => ['nullable', 'boolean'], 'mine' => ['nullable', 'boolean']]);
        $query = $this->work->visible($request, 'work_orders', assignable: true)
            ->join('properties', 'properties.id', '=', 'work_orders.property_id')
            ->orderByDesc('work_orders.created_at')->orderByDesc('work_orders.id');
        if (! empty($data['property_id'])) {
            $query->where('work_orders.property_id', $data['property_id']);
        }
        if (! empty($data['open'])) {
            $query->whereNotIn('work_orders.status', ['completed', 'cancelled']);
        }
        if (! empty($data['mine'])) {
            $query->where('work_orders.assignee_id', $this->work->membership($request));
        }
        $page = $query->paginate(25, ['work_orders.*', 'properties.name as property']);
        $page->through(fn (object $row) => $this->present($request, $row));

        return response()->json($page);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->full($request, $id);

        return response()->json(['data' => $this->present($request, $row) + [
            'history' => $this->work->table('work_order_events')->join('users', 'users.id', '=', 'work_order_events.user_id')
                ->where('work_order_id', $id)->orderBy('work_order_events.created_at')->orderBy('work_order_events.id')
                ->get(['users.name', 'action', 'note', 'work_order_events.created_at'])
                ->map(fn (\stdClass $e) => ['by' => $e->name, 'action' => $e->action, 'note' => $e->note, 'at' => $e->created_at]),
        ]]);
    }

    /** Who work can be given to. */
    public function assignees(): JsonResponse
    {
        return response()->json(['data' => $this->work->table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')
            ->where('memberships.status', 'active')->orderBy('users.name')->get(['memberships.id', 'users.name'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'], 'unit_id' => ['nullable', 'uuid'], 'request_id' => ['nullable', 'uuid'],
            'title' => ['required', 'string', 'max:150'], 'instructions' => ['nullable', 'string', 'max:4000'],
            'category' => ['required', Rule::in(Work::CATEGORIES)], 'priority' => ['required', Rule::in(Work::PRIORITIES)],
            'vendor_id' => ['nullable', 'uuid'], 'assignee_id' => ['nullable', 'uuid'],
            'scheduled_on' => ['nullable', 'date_format:Y-m-d'], 'estimate' => ['nullable', 'string', 'max:24'],
        ]);
        $property = $this->work->property($request, $data['property_id'], $data['unit_id'] ?? null);
        if (! empty($data['request_id'])) {
            $reported = $this->work->find($request, 'maintenance_requests', $data['request_id']);
            abort_unless($reported->property_id === $property->id, 404);
            abort_if(in_array($reported->status, ['resolved', 'cancelled'], true), 409, 'This request is closed.');
        }
        $this->vendor($data['vendor_id'] ?? null);
        $currency = (string) $property->getAttribute('currency');
        $user = $this->user($request);
        $id = $this->work->open([
            'property_id' => $property->id, 'unit_id' => $data['unit_id'] ?? null, 'request_id' => $data['request_id'] ?? null,
            'title' => $data['title'], 'instructions' => $data['instructions'] ?? null, 'category' => $data['category'],
            'priority' => $data['priority'], 'vendor_id' => $data['vendor_id'] ?? null,
            'assignee_id' => $this->work->assignee($data['assignee_id'] ?? null), 'scheduled_on' => $data['scheduled_on'] ?? null,
            'estimate' => $this->amount($data['estimate'] ?? null, $currency), 'currency' => $currency,
        ], $user);
        $this->audit->record($user, 'work_order.created', 'work_order', $id);
        $this->tell($data['assignee_id'] ?? null, $data['title']);

        return response()->json(['data' => $this->present($request, $this->full($request, $id))], 201);
    }

    /** Changes who does it, when, and the estimate. */
    public function assign(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => ['present', 'nullable', 'uuid'], 'assignee_id' => ['present', 'nullable', 'uuid'],
            'scheduled_on' => ['present', 'nullable', 'date_format:Y-m-d'], 'estimate' => ['present', 'nullable', 'string', 'max:24'],
        ]);
        $order = $this->openOrder($request, $id);
        $this->vendor($data['vendor_id']);
        $estimate = $this->amount($data['estimate'], $order->currency);
        $limit = $this->work->limit($order->property_id);
        // A higher figure than was agreed goes back for approval.
        $needs = $limit !== null && (int) $estimate > max($limit, (int) $order->approved_amount);
        $status = $needs ? 'awaiting_approval' : ($order->status === 'in_progress' ? 'in_progress'
            : ($data['vendor_id'] !== null || $data['assignee_id'] !== null ? 'assigned' : 'open'));
        $this->work->update('work_orders', $id, ['vendor_id' => $data['vendor_id'],
            'assignee_id' => $this->work->assignee($data['assignee_id']), 'scheduled_on' => $data['scheduled_on'],
            'estimate' => $estimate, 'status' => $status]);
        $this->work->event($id, 'assigned', $this->user($request));
        $this->audit->record($this->user($request), 'work_order.assigned', 'work_order', $id, after: $data);
        if ($data['assignee_id'] !== $order->assignee_id) {
            $this->tell($data['assignee_id'], $order->title);
        }

        return response()->json(['data' => $this->present($request, $this->full($request, $id))]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $order = $this->openOrder($request, $id);
        abort_unless($order->status === 'awaiting_approval', 409, 'This work order is not waiting for approval.');
        $this->work->update('work_orders', $id, ['approved_amount' => $order->estimate, 'approved_by' => $this->user($request),
            'status' => $order->vendor_id !== null || $order->assignee_id !== null ? 'assigned' : 'open']);
        $this->work->event($id, 'approved', $this->user($request), $data['note'] ?? null);
        $this->audit->record($this->user($request), 'work_order.approved', 'work_order', $id);

        return response()->json(null, 204);
    }

    /** Start, complete or cancel. Staff may do the first two on work assigned to them. */
    public function status(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['in_progress', 'completed', 'cancelled'])],
            'note' => ['nullable', 'required_if:status,completed', 'string', 'max:500'],
        ]);
        $order = $this->openOrder($request, $id);
        $this->work->mayWorkOn($request, $order, Permissions::MAINTENANCE_MANAGE);
        abort_if($data['status'] === 'cancelled' && ! $this->work->can($request, Permissions::MAINTENANCE_MANAGE), 403);
        abort_if($data['status'] === 'cancelled' && $order->bill_id !== null, 409, 'A billed work order cannot be cancelled.');
        abort_if($data['status'] !== 'cancelled' && $order->status === 'awaiting_approval', 409, 'This work has not been approved.');
        $this->work->update('work_orders', $id, ['status' => $data['status']]
            + ($data['status'] === 'completed' ? ['completed_at' => now(), 'completion_note' => $data['note']] : []));
        $this->work->event($id, $data['status'], $this->user($request), $data['note'] ?? null);
        $this->audit->record($this->user($request), 'work_order.'.$data['status'], 'work_order', $id);
        if ($order->request_id !== null && $data['status'] === 'completed' && ! $this->work->table('work_orders')
            ->where('request_id', $order->request_id)->whereNotIn('status', ['completed', 'cancelled'])->exists()) {
            $this->work->update('maintenance_requests', $order->request_id, ['status' => 'resolved']);
        }

        return response()->json(null, 204);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'review' => ['nullable', 'string', 'max:255']]);
        $order = $this->work->find($request, 'work_orders', $id);
        abort_unless($order->status === 'completed' && $order->vendor_id !== null, 409, 'Only completed contractor work can be rated.');
        $this->work->update('work_orders', $id, $data);
        $this->audit->record($this->user($request), 'work_order.reviewed', 'work_order', $id, after: $data);

        return response()->json(null, 204);
    }

    /** Records the contractor's invoice, which posts the cost to the books. */
    public function bill(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'max:24'], 'reference' => ['required', 'string', 'max:100'],
            'account_id' => ['nullable', 'uuid'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
        ]);
        $order = $this->work->find($request, 'work_orders', $id, assignable: true);
        abort_unless($order->status === 'completed', 409, 'Complete the work before billing it.');
        abort_if($order->bill_id !== null, 409, 'This work order already has a bill.');
        abort_if($order->vendor_id === null, 409, 'This work had no contractor to bill.');
        $vendor = $this->work->table('vendors')->where('id', $order->vendor_id)->first() ?? abort(404);
        $property = Property::query()->findOrFail($order->property_id);
        $books = Books::query()->where('legal_entity_id', $property->getAttribute('legal_entity_id'))->lockForUpdate()->first();
        abort_if($books === null, 409, 'Set up the books for this legal entity first.');
        if ($this->work->table('work_orders')->join('bills', 'bills.id', '=', 'work_orders.bill_id')
            ->where('work_orders.vendor_id', $order->vendor_id)->whereNull('bills.voided_at')->where('bills.reference', $data['reference'])->exists()) {
            throw ValidationException::withMessages(['reference' => 'This contractor’s invoice number is already recorded.']);
        }
        $amount = $this->amount($data['amount'], $order->currency);
        $limit = $this->work->limit($order->property_id);
        abort_if($limit !== null && $amount > max($limit, (int) $order->approved_amount), 409,
            'This is more than the owner’s limit and was not approved.');
        $bill = $this->payables->record($books, $property, [
            'payee' => (string) $vendor->name, 'reference' => $data['reference'], 'description' => $order->title,
            'amount' => (int) $amount, 'currency' => $order->currency, 'issued_on' => $data['issued_on'], 'due_on' => $data['due_on'],
            'account_id' => $data['account_id'] ?? null, 'request_key' => $order->id, 'request_hash' => hash('sha256', $order->id),
        ], $this->user($request));
        $this->work->update('work_orders', $id, ['bill_id' => $bill]);
        $this->work->event($id, 'billed', $this->user($request), $data['reference']);
        $this->audit->record($this->user($request), 'work_order.billed', 'work_order', $id, after: $data);

        return response()->json(['data' => ['bill_id' => $bill]], 201);
    }

    private function openOrder(Request $request, string $id): \stdClass
    {
        $order = $this->work->find($request, 'work_orders', $id, assignable: true);
        abort_if(in_array($order->status, ['completed', 'cancelled'], true), 409, "This work order is {$order->status}.");

        return $order;
    }

    private function full(Request $request, string $id): \stdClass
    {
        $row = $this->work->visible($request, 'work_orders', assignable: true)
            ->join('properties', 'properties.id', '=', 'work_orders.property_id')->where('work_orders.id', $id)
            ->first(['work_orders.*', 'properties.name as property']);
        abort_if($row === null, 404);

        /** @var \stdClass $row */
        return $row;
    }

    private function vendor(?string $id): void
    {
        abort_if($id !== null && ! $this->work->table('vendors')->where('id', $id)->where('active', true)->exists(), 404);
    }

    private function amount(?string $input, string $currency): ?int
    {
        if ($input === null || $input === '') {
            return null;
        }
        try {
            $amount = Money::parse($input, $currency)->amount;
        } catch (InvalidArgumentException|OverflowException) {
            $amount = -1;
        }
        if ($amount < 0) {
            throw ValidationException::withMessages(['estimate' => "Enter an amount in {$currency}."]);
        }

        return $amount;
    }

    private function tell(?string $membership, string $title): void
    {
        if ($membership === null) {
            return;
        }
        $email = DB::table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')
            ->where('memberships.id', $membership)->value('users.email');
        if (is_string($email)) {
            Mail::to($email)->queue(new WorkAssigned($title, rtrim((string) config('app.frontend_url'), '/').'/maintenance'));
        }
    }

    private function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    /** @return array<string, mixed> */
    private function present(Request $request, object $row): array
    {
        /** @var \stdClass $row */
        $money = fn (mixed $amount) => $amount === null ? null : ['amount' => (int) $amount, 'currency' => $row->currency];

        return ['id' => $row->id, 'property_id' => $row->property_id, 'property' => $row->property, 'title' => $row->title,
            'instructions' => $row->instructions, 'category' => $row->category, 'priority' => $row->priority,
            'status' => $row->status, 'vendor_id' => $row->vendor_id, 'assignee_id' => $row->assignee_id,
            'mine' => $row->assignee_id === $this->work->membership($request), 'scheduled_on' => $row->scheduled_on,
            'estimate' => $money($row->estimate), 'completion_note' => $row->completion_note,
            'billed' => $row->bill_id !== null, 'rating' => $row->rating === null ? null : (int) $row->rating];
    }
}
