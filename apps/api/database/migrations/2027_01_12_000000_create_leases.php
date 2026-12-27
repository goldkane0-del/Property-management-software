<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->tenant('leases', function (Blueprint $table) {
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->uuid('application_id')->nullable();
            $table->uuid('previous_lease_id')->nullable();
            $table->string('type', 24);
            $table->string('status', 16);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->bigInteger('rent_amount');
            $table->char('currency', 3);
            $table->string('frequency', 16);
            $table->bigInteger('deposit_amount')->default(0);
            $table->string('deposit_holder', 16);
            $table->string('late_fee_type', 16);
            $table->bigInteger('late_fee_amount')->nullable();
            $table->unsignedInteger('late_fee_bps')->nullable();
            $table->unsignedSmallInteger('grace_days')->default(0);
            $table->date('terminated_on')->nullable();
            $table->string('termination_reason')->nullable();
            TenantSchema::foreign($table, 'property_id', 'properties');
            TenantSchema::foreign($table, 'application_id', 'applications');
            $table->foreign(['organisation_id', 'property_id', 'unit_id'])
                ->references(['organisation_id', 'property_id', 'id'])->on('units')->restrictOnDelete();
            $table->index(['organisation_id', 'unit_id']);
        });
        // A lease points at the one it renews.
        Schema::table('leases', fn (Blueprint $table) => TenantSchema::foreign($table, 'previous_lease_id', 'leases'));
        $this->check('leases', "status in ('draft', 'active', 'terminated') and rent_amount > 0 and deposit_amount >= 0 "
            .'and (ends_on is null or ends_on >= starts_on) and (terminated_on is null or terminated_on >= starts_on)');

        $this->tenant('lease_tenants', function (Blueprint $table) {
            $table->uuid('lease_id');
            $table->uuid('tenant_id');
            $table->boolean('is_primary');
            TenantSchema::foreign($table, 'lease_id', 'leases');
            TenantSchema::foreign($table, 'tenant_id', 'tenants');
            $table->unique(['organisation_id', 'lease_id', 'tenant_id']);
        });
        DB::statement('create unique index lease_tenants_one_primary on lease_tenants (organisation_id, lease_id) where is_primary');

        $this->tenant('lease_charges', function (Blueprint $table) {
            $table->uuid('lease_id');
            $table->string('name', 100);
            $table->bigInteger('amount');
            TenantSchema::foreign($table, 'lease_id', 'leases');
        });
        $this->check('lease_charges', 'amount > 0');

        $this->tenant('lease_amendments', function (Blueprint $table) {
            $table->uuid('lease_id');
            $table->date('effective_on');
            $table->bigInteger('rent_amount')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('note');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'lease_id', 'leases');
        });
        // An amendment is history: it is never rewritten.
        DB::statement('revoke update, delete on table lease_amendments from pms_app');

        $this->tenant('signature_requests', function (Blueprint $table) {
            $table->uuid('lease_id');
            $table->string('provider', 32);
            $table->string('reference', 128);
            $table->string('status', 16);
            $table->string('summary');
            $table->boolean('is_test');
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'lease_id', 'leases');
            $table->unique(['organisation_id', 'provider', 'reference']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->uuid('lease_id')->nullable();
            TenantSchema::foreign($table, 'lease_id', 'leases');
        });
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('lease_id'));
        foreach (['signature_requests', 'lease_amendments', 'lease_charges', 'lease_tenants', 'leases'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function check(string $table, string $rule): void
    {
        DB::statement("alter table {$table} add constraint {$table}_rule check ({$rule})");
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
