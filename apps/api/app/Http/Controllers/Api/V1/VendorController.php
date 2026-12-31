<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Audit\Audit;
use App\Support\Maintenance\Work;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Contractors and suppliers, with how their work has gone and what they have billed. */
final class VendorController
{
    public function __construct(private readonly Work $work, private readonly Audit $audit) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->work->table('vendors')->orderByDesc('active')->orderBy('name')->get()
            ->map(fn (\stdClass $row) => $this->present($row))]);
    }

    /** Work history, and the bills raised from it. */
    public function show(Request $request, string $id): JsonResponse
    {
        $vendor = $this->vendor($id);
        $orders = $this->work->visible($request, 'work_orders', assignable: true)->where('vendor_id', $id)
            ->orderByDesc('work_orders.created_at')->limit(100)->get();
        $bills = $this->work->table('bills')->whereIn('id', $orders->pluck('bill_id')->filter())->orderByDesc('dated_on')->get();
        // What was paid is for those who may see the books.
        $money = $this->work->can($request, 'ledger.view');

        return response()->json(['data' => $this->present($vendor) + [
            'work' => $orders->map(fn (\stdClass $order) => ['id' => $order->id, 'title' => $order->title,
                'status' => $order->status, 'rating' => $order->rating === null ? null : (int) $order->rating, 'review' => $order->review]),
            'bills' => $money ? $bills->map(function (\stdClass $bill) {
                $paid = (int) $this->work->table('bill_payments')->where('bill_id', $bill->id)->sum('amount');

                return ['id' => $bill->id, 'reference' => $bill->reference, 'date' => $bill->dated_on,
                    'amount' => ['amount' => (int) $bill->amount, 'currency' => $bill->currency],
                    'paid' => ['amount' => $paid, 'currency' => $bill->currency]];
            }) : [],
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $id = $this->work->insert('vendors', $data);
        $this->log($request, 'vendor.added', $id);

        return response()->json(['data' => $this->present($this->vendor($id))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->vendor($id);
        $this->work->update('vendors', $id, $this->validated($request));
        $this->log($request, 'vendor.updated', $id);

        return response()->json(['data' => $this->present($this->vendor($id))]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'categories' => ['present', 'array'],
            'categories.*' => ['distinct', Rule::in(Work::CATEGORIES)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $data['categories'] = implode(',', $data['categories']);

        return $data;
    }

    private function vendor(string $id): \stdClass
    {
        $row = $this->work->table('vendors')->where('id', $id)->first();
        abort_if($row === null, 404);

        /** @var \stdClass $row */
        return $row;
    }

    /** @return array<string, mixed> */
    private function present(\stdClass $row): array
    {
        $done = $this->work->table('work_orders')->where('vendor_id', $row->id)->where('status', 'completed');
        $rating = (clone $done)->whereNotNull('rating')->avg('rating');

        return ['id' => $row->id, 'name' => $row->name, 'contact_name' => $row->contact_name, 'email' => $row->email,
            'phone' => $row->phone, 'categories' => $row->categories === '' ? [] : explode(',', (string) $row->categories),
            'notes' => $row->notes, 'active' => (bool) $row->active, 'completed' => $done->count(),
            'rating' => $rating === null ? null : round((float) $rating, 1)];
    }

    private function log(Request $request, string $action, string $id): void
    {
        $this->audit->record((string) $request->user()?->getAuthIdentifier(), $action, 'vendor', $id);
    }
}
