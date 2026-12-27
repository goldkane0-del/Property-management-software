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
        // A person or body the company deals with. Owners and tenants are roles a party can hold.
        $this->tenant('parties', function (Blueprint $table) {
            $table->string('kind', 16);
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('address')->nullable();
        });
        $this->check('parties', "kind in ('individual', 'company', 'trust', 'partnership', 'association')");

        $this->tenant('owners', function (Blueprint $table) {
            $table->uuid('party_id');
            TenantSchema::foreign($table, 'party_id', 'parties');
            $table->unique(['organisation_id', 'party_id']);
        });

        $this->tenant('tenants', function (Blueprint $table) {
            $table->uuid('party_id');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'party_id', 'parties');
            $table->unique(['organisation_id', 'party_id']);
        });

        $this->tenant('emergency_contacts', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->string('name');
            $table->string('relationship', 64);
            $table->string('phone', 32);
            TenantSchema::foreign($table, 'tenant_id', 'tenants');
        });

        $this->tenant('ownerships', function (Blueprint $table) {
            $this->held($table);
            // Hundredths of a percent: 10000 is the whole property.
            $table->unsignedInteger('share_bps');
        });
        $this->check('ownerships', 'share_bps between 1 and 10000 and (ends_on is null or ends_on >= starts_on)');

        $this->tenant('management_agreements', function (Blueprint $table) {
            $this->held($table);
            $table->string('fee_basis', 24);
            $table->unsignedInteger('fee_rate_bps')->nullable();
            $table->bigInteger('fee_amount')->nullable();
            $table->bigInteger('reserve_amount')->default(0);
            $table->bigInteger('approval_limit')->default(0);
            $table->char('currency', 3);
        });
        $this->check('management_agreements', 'ends_on is null or ends_on >= starts_on');

        $this->tenant('head_leases', function (Blueprint $table) {
            $this->held($table);
            $table->bigInteger('rent_amount');
            $table->char('currency', 3);
            $table->string('frequency', 16);
        });
        $this->check('head_leases', 'rent_amount > 0 and (ends_on is null or ends_on >= starts_on)');

        $this->tenant('applications', function (Blueprint $table) {
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->uuid('tenant_id');
            $table->string('status', 16);
            $table->date('desired_start')->nullable();
            $table->bigInteger('monthly_income')->nullable();
            $table->char('currency', 3);
            $table->string('employer')->nullable();
            $table->text('message')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            TenantSchema::foreign($table, 'property_id', 'properties');
            TenantSchema::foreign($table, 'tenant_id', 'tenants');
            $table->foreign(['organisation_id', 'property_id', 'unit_id'])
                ->references(['organisation_id', 'property_id', 'id'])->on('units')->restrictOnDelete();
        });
        $this->check('applications', "status in ('submitted', 'under_review', 'approved', 'declined', 'withdrawn')");
        DB::statement("create unique index applications_one_open on applications (organisation_id, tenant_id, unit_id) where status in ('submitted', 'under_review')");

        $this->tenant('screening_checks', function (Blueprint $table) {
            $table->uuid('application_id');
            $table->string('provider', 32);
            $table->string('reference', 128);
            $table->string('status', 16);
            $table->string('summary');
            $table->boolean('is_test');
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'application_id', 'applications');
            $table->unique(['organisation_id', 'provider', 'reference']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->uuid('owner_id')->nullable();
            $table->uuid('tenant_id')->nullable();
            TenantSchema::foreign($table, 'owner_id', 'owners');
            TenantSchema::foreign($table, 'tenant_id', 'tenants');
        });
        $this->check('documents', 'num_nonnulls(property_id, owner_id, tenant_id) <= 1', 'documents_one_subject');
    }

    public function down(): void
    {
        DB::statement('alter table documents drop constraint documents_one_subject');
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn(['owner_id', 'tenant_id']));
        foreach (['screening_checks', 'applications', 'head_leases', 'management_agreements', 'ownerships',
            'emergency_contacts', 'tenants', 'owners', 'parties'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** A dated interest of one owner in one property. */
    private function held(Blueprint $table): void
    {
        $table->uuid('property_id');
        $table->uuid('owner_id');
        $table->date('starts_on');
        $table->date('ends_on')->nullable();
        TenantSchema::foreign($table, 'property_id', 'properties');
        TenantSchema::foreign($table, 'owner_id', 'owners');
    }

    private function check(string $table, string $rule, ?string $name = null): void
    {
        DB::statement("alter table {$table} add constraint ".($name ?? "{$table}_rule")." check ({$rule})");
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
