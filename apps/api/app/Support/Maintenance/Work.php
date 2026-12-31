<?php

namespace App\Support\Maintenance;

use App\Models\Membership;
use App\Models\Property;
use App\Support\Access\Permissions;
use App\Support\Access\PropertyScope;
use App\Support\Database\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What maintenance and inspection records share: who sees them, and how they are written. */
final class Work
{
    public const CATEGORIES = ['plumbing', 'electrical', 'hvac', 'appliance', 'structural', 'cleaning', 'pest', 'security', 'grounds', 'general'];

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public function __construct(private readonly TenantContext $context, private readonly PropertyScope $properties) {}

    public function table(string $name): Builder
    {
        return DB::table($name)->where("{$name}.organisation_id", $this->context->organisationId());
    }

    /** @param array<string, mixed> $values */
    public function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid7();
        DB::table($table)->insert($values + ['id' => $id, 'organisation_id' => $this->context->organisationId(),
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @param array<string, mixed> $values */
    public function update(string $table, string $id, array $values): void
    {
        $this->table($table)->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    public function can(Request $request, string $permission): bool
    {
        return in_array($permission, (array) $request->attributes->get('permissions'), true);
    }

    public function membership(Request $request): string
    {
        /** @var Membership $member */
        $member = $request->attributes->get('membership');

        return $member->id;
    }

    /**
     * Rows of a table that has a property: those of properties in scope, and, where the table
     * has an assignee, the person's own assignments.
     */
    public function visible(Request $request, string $table, bool $assignable = false): Builder
    {
        $scope = $this->properties->properties($request)->select('properties.id');

        return $this->table($table)->where(function (Builder $query) use ($table, $scope, $assignable, $request) {
            $query->whereIn("{$table}.property_id", $scope);
            if ($assignable) {
                $query->orWhere("{$table}.assignee_id", $this->membership($request));
            }
        });
    }

    /** A record the person may see, locked so that two changes to it happen one at a time. */
    public function find(Request $request, string $table, string $id, bool $assignable = false): \stdClass
    {
        $row = $this->visible($request, $table, $assignable)->where("{$table}.id", $id)->lockForUpdate()->first();
        abort_if($row === null, 404);

        /** @var \stdClass $row */
        return $row;
    }

    /** Managers may change any record they can see; others only what is assigned to them. */
    public function mayWorkOn(Request $request, \stdClass $row, string $manage): void
    {
        abort_unless($this->can($request, $manage)
            || ($this->can($request, Permissions::MAINTENANCE_WORK) && $row->assignee_id === $this->membership($request)), 403);
    }

    /** A property in scope that can still take new records, with a unit of its own if one is named. */
    public function property(Request $request, string $id, ?string $unit): Property
    {
        $property = $this->properties->find($request, $id);
        abort_if($property->archived_at !== null, 409, 'Restore this property first.');
        abort_if($unit !== null && ! $this->table('units')->where('property_id', $property->id)->where('id', $unit)->exists(), 404);

        return $property;
    }

    public function assignee(?string $membership): ?string
    {
        abort_if($membership !== null && ! $this->table('memberships')->where('id', $membership)->where('status', 'active')->exists(), 404);

        return $membership;
    }

    /**
     * The amount above which work needs approval: the management agreement's limit, or null for
     * the company's own property and where no limit is set.
     */
    public function limit(string $property): ?int
    {
        $today = now()->toDateString();
        $limit = (int) $this->table('management_agreements')->where('property_id', $property)->where('starts_on', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->value('approval_limit');

        return $limit > 0 ? $limit : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function open(array $values, string $user): string
    {
        $limit = $this->limit((string) $values['property_id']);
        $status = $limit !== null && (int) ($values['estimate'] ?? 0) > $limit ? 'awaiting_approval'
            : (($values['assignee_id'] ?? null) !== null || ($values['vendor_id'] ?? null) !== null ? 'assigned' : 'open');
        $id = $this->insert('work_orders', $values + ['status' => $status, 'created_by' => $user]);
        $this->event($id, 'created', $user);
        if (($values['request_id'] ?? null) !== null) {
            $this->update('maintenance_requests', (string) $values['request_id'], ['status' => 'in_progress']);
        }

        return $id;
    }

    public function event(string $workOrder, string $action, string $user, ?string $note = null): void
    {
        $this->insert('work_order_events', ['work_order_id' => $workOrder, 'action' => $action, 'user_id' => $user, 'note' => $note]);
    }
}
