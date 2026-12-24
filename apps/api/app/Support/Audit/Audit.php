<?php

namespace App\Support\Audit;

use App\Support\Database\TenantContext;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Writes to the append-only log, in the same transaction as the change it describes. */
final class Audit
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $userId, string $action, string $type, string $id, ?array $before = null, ?array $after = null): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid7(),
            'organisation_id' => $this->context->organisationId(),
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $id,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'ip_address' => request()->ip(),
            'request_id' => Context::get('request_id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
