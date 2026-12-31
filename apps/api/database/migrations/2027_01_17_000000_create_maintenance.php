<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['maintenance_files', 'inspection_items', 'inspections', 'inspection_templates',
        'work_order_events', 'work_orders', 'maintenance_schedules', 'maintenance_requests', 'vendors'];

    public function up(): void
    {
        $this->tenant('vendors', function (Blueprint $table) {
            $table->string('name');
            $table->string('contact_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('categories', 300)->default('');
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
        });

        $this->tenant('maintenance_requests', function (Blueprint $table) {
            $this->place($table);
            $this->job($table);
            $table->text('description');
            $table->uuid('tenant_id')->nullable();
            $table->string('status', 12);
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'tenant_id', 'tenants');
        });
        DB::statement("alter table maintenance_requests add constraint maintenance_requests_rule check (status in ('open', 'in_progress', 'resolved', 'cancelled'))");

        $this->tenant('maintenance_schedules', function (Blueprint $table) {
            $this->place($table);
            $this->job($table);
            $table->text('instructions')->nullable();
            $table->unsignedSmallInteger('every_months');
            $table->date('next_on');
            $table->uuid('vendor_id')->nullable();
            $table->boolean('active')->default(true);
            TenantSchema::foreign($table, 'vendor_id', 'vendors');
        });

        $this->tenant('work_orders', function (Blueprint $table) {
            $this->place($table);
            $this->job($table);
            $table->text('instructions')->nullable();
            $table->uuid('request_id')->nullable();
            $table->uuid('schedule_id')->nullable();
            $table->string('status', 20);
            $table->uuid('vendor_id')->nullable();
            $table->uuid('assignee_id')->nullable();
            $table->date('scheduled_on')->nullable();
            $table->bigInteger('estimate')->nullable();
            // The largest amount someone with the right to approve has agreed to.
            $table->bigInteger('approved_amount')->nullable();
            $table->char('currency', 3);
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->text('completion_note')->nullable();
            $table->uuid('bill_id')->nullable();
            $table->unsignedSmallInteger('rating')->nullable();
            $table->string('review')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'request_id', 'maintenance_requests');
            TenantSchema::foreign($table, 'schedule_id', 'maintenance_schedules');
            TenantSchema::foreign($table, 'vendor_id', 'vendors');
            TenantSchema::foreign($table, 'assignee_id', 'memberships');
            TenantSchema::foreign($table, 'bill_id', 'bills');
        });
        DB::statement("alter table work_orders add constraint work_orders_rule check (status in ('awaiting_approval', 'open', 'assigned', 'in_progress', 'completed', 'cancelled') and (rating is null or rating between 1 and 5) and (estimate is null or estimate >= 0))");

        $this->tenant('work_order_events', function (Blueprint $table) {
            $table->uuid('work_order_id');
            $table->string('action', 24);
            $table->string('note', 500)->nullable();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'work_order_id', 'work_orders');
        });
        DB::statement('revoke update, delete, truncate on table work_order_events from pms_app');

        $this->tenant('inspection_templates', function (Blueprint $table) {
            $table->string('name', 100);
            // One checklist entry per line.
            $table->text('items');
            $table->unique(['organisation_id', 'name']);
        });
        $this->tenant('inspections', function (Blueprint $table) {
            $this->place($table);
            $table->string('kind', 12);
            $table->date('scheduled_on');
            $table->uuid('assignee_id')->nullable();
            $table->string('status', 12);
            $table->text('summary')->nullable();
            $table->timestampTz('completed_at')->nullable();
            TenantSchema::foreign($table, 'assignee_id', 'memberships');
        });
        $this->tenant('inspection_items', function (Blueprint $table) {
            $table->uuid('inspection_id');
            $table->unsignedSmallInteger('position');
            $table->string('name', 150);
            $table->string('condition', 4)->nullable();
            $table->string('note', 500)->nullable();
            $table->boolean('defect')->default(false);
            $table->uuid('work_order_id')->nullable();
            TenantSchema::foreign($table, 'inspection_id', 'inspections');
            TenantSchema::foreign($table, 'work_order_id', 'work_orders');
        });

        $this->tenant('maintenance_files', function (Blueprint $table) {
            $table->uuid('vendor_id')->nullable();
            $table->uuid('work_order_id')->nullable();
            $table->uuid('inspection_id')->nullable();
            $table->string('kind', 10);
            $table->string('name');
            $table->string('mime_type', 100);
            $table->string('storage_key');
            TenantSchema::foreign($table, 'vendor_id', 'vendors');
            TenantSchema::foreign($table, 'work_order_id', 'work_orders');
            TenantSchema::foreign($table, 'inspection_id', 'inspections');
        });
        DB::statement('alter table maintenance_files add constraint maintenance_files_subject check (num_nonnulls(vendor_id, work_order_id, inspection_id) = 1)');
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** A property, and optionally one of its units. */
    private function place(Blueprint $table): void
    {
        $table->uuid('property_id');
        $table->uuid('unit_id')->nullable();
        TenantSchema::foreign($table, 'property_id', 'properties');
        $table->foreign(['organisation_id', 'property_id', 'unit_id'])
            ->references(['organisation_id', 'property_id', 'id'])->on('units')->restrictOnDelete();
    }

    private function job(Blueprint $table): void
    {
        $table->string('title', 150);
        $table->string('category', 24);
        $table->string('priority', 8);
    }

    /** @param Closure(Blueprint): void $columns */
    private function tenant(string $name, Closure $columns): void
    {
        TenantSchema::create($name, function (Blueprint $table) use ($columns) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $columns($table);
        });
    }
};
