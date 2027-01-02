<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Lease;
use App\Support\Access\PropertyScope;
use App\Support\Billing\Billing;
use App\Support\Database\TenantContext;
use App\Support\Gateways\Checkouts;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Online payment links that staff send to tenants. Creating and checking one talks to the
 * provider, so those routes run outside the request transaction.
 */
final class CheckoutController
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Billing $billing,
        private readonly Checkouts $checkouts,
        private readonly PropertyScope $properties,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['lease_id' => ['required', 'uuid']]);
        $this->lease($request, $data['lease_id']);

        return response()->json(['data' => $this->billing->table('checkouts')->where('lease_id', $data['lease_id'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()->map(fn (object $row) => $this->present($row))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lease_id' => ['required', 'uuid'],
            'gateway_account_id' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'max:24'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        $key = (string) $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422, 'An Idempotency-Key header holding a UUID is required.');
        $hash = hash('sha256', (string) json_encode($data));
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();

        $id = $this->checkouts->create($organisation, $user, $key, $hash, $data,
            fn () => $this->lease($request, $data['lease_id']));

        return response()->json(['data' => $this->context->run($organisation,
            fn () => $this->present($this->billing->table('checkouts')->where('id', $id)->first() ?? abort(404)), userId: $user)], 201);
    }

    /** Asks the provider now, for when a notification has not arrived. */
    public function check(Request $request, string $id): JsonResponse
    {
        $organisation = (string) $request->header('X-Organisation-Id');
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->context->run($organisation, function () use ($request, $id) {
            $row = $this->billing->table('checkouts')->where('id', $id)->first();
            abort_if($row === null, 404);
            $this->lease($request, (string) $row->lease_id);
        }, userId: $user);
        try {
            $status = $this->checkouts->settle($organisation, $id);
        } catch (RequestException|ConnectionException $error) {
            report($error);
            abort(502, 'The payment provider could not be reached.');
        }

        return response()->json(['data' => ['status' => $status]]);
    }

    private function lease(Request $request, string $id): Lease
    {
        return Lease::query()->whereIn('property_id', $this->properties->properties($request)->select('properties.id'))
            ->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        /** @var \stdClass $row */
        return ['id' => $row->id, 'amount' => ['amount' => (int) $row->amount, 'currency' => $row->currency],
            'status' => $row->status, 'url' => $row->status === 'open' ? $row->url : null, 'problem' => $row->problem,
            'created_at' => $row->created_at];
    }
}
