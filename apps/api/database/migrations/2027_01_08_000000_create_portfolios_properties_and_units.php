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
        $this->tenant('properties', function (Blueprint $table) {
            $table->uuid('legal_entity_id');
            $table->uuid('branch_id')->nullable();
            $table->string('name');
            $table->string('type', 32);
            $table->char('currency', 3);
            $table->string('address_line');
            $table->string('city', 100);
            $table->string('region', 100)->nullable();
            $table->char('country', 2);
            $table->string('postal_code', 32)->nullable();
            $table->text('description')->nullable();
            $table->timestampTz('archived_at')->nullable();
            TenantSchema::foreign($table, 'legal_entity_id', 'legal_entities');
            TenantSchema::foreign($table, 'branch_id', 'branches');
            $table->unique(['organisation_id', 'name']);
        });

        $this->tenant('buildings', function (Blueprint $table) {
            $table->uuid('property_id');
            $table->string('name', 100);
            TenantSchema::foreign($table, 'property_id', 'properties');
            $table->unique(['organisation_id', 'property_id', 'name']);
            // Lets a unit require that its building belongs to its property.
            $table->unique(['organisation_id', 'property_id', 'id']);
        });

        $this->tenant('units', function (Blueprint $table) {
            $table->uuid('property_id');
            $table->uuid('building_id')->nullable();
            $table->string('number', 32);
            $table->string('type', 32);
            $table->decimal('size', 12, 2)->nullable();
            $table->string('size_unit', 4)->nullable();
            $table->unsignedSmallInteger('bedrooms')->nullable();
            $table->string('status', 16)->default('vacant');
            $table->timestampTz('archived_at')->nullable();
            TenantSchema::foreign($table, 'property_id', 'properties');
            $table->foreign(['organisation_id', 'property_id', 'building_id'])
                ->references(['organisation_id', 'property_id', 'id'])->on('buildings')->restrictOnDelete();
            $table->unique(['organisation_id', 'property_id', 'number']);
            $table->index(['organisation_id', 'status']);
        });
        DB::statement("alter table units add constraint units_status check (status in ('vacant', 'occupied', 'unavailable'))");
        DB::statement('alter table units add constraint units_size check ((size is null) = (size_unit is null) and (size is null or size > 0))');

        $this->tenant('portfolios', function (Blueprint $table) {
            $table->string('name');
            $table->unique(['organisation_id', 'name']);
        });

        $this->tenant('portfolio_properties', function (Blueprint $table) {
            $table->uuid('portfolio_id');
            $table->uuid('property_id');
            TenantSchema::foreign($table, 'portfolio_id', 'portfolios');
            TenantSchema::foreign($table, 'property_id', 'properties');
            $table->unique(['organisation_id', 'portfolio_id', 'property_id']);
        });

        // What a member is assigned to: one property or one portfolio per row.
        $this->tenant('membership_scopes', function (Blueprint $table) {
            $table->uuid('membership_id');
            $table->uuid('portfolio_id')->nullable();
            $table->uuid('property_id')->nullable();
            TenantSchema::foreign($table, 'membership_id', 'memberships');
            TenantSchema::foreign($table, 'portfolio_id', 'portfolios');
            TenantSchema::foreign($table, 'property_id', 'properties');
        });
        DB::statement('alter table membership_scopes add constraint membership_scopes_one_target check (num_nonnulls(portfolio_id, property_id) = 1)');
    }

    public function down(): void
    {
        foreach (['membership_scopes', 'portfolio_properties', 'portfolios', 'units', 'buildings', 'properties'] as $table) {
            Schema::dropIfExists($table);
        }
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
