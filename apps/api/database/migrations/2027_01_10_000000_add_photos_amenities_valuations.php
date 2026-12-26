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
        Schema::table('properties', fn (Blueprint $table) => $table->string('status', 24)->default('active'));
        DB::statement("alter table properties add constraint properties_status check (status in ('active', 'under_renovation', 'inactive'))");

        $this->tenant('photos', function (Blueprint $table) {
            $table->uuid('property_id');
            $table->uuid('unit_id')->nullable();
            $table->string('caption')->nullable();
            $table->string('mime_type', 64);
            $table->string('storage_key');
            $this->parents($table);
        });

        $this->tenant('amenities', function (Blueprint $table) {
            $table->string('name', 100);
            $table->string('kind', 16);
            $table->unique(['organisation_id', 'name']);
        });

        $this->tenant('amenity_links', function (Blueprint $table) {
            $table->uuid('amenity_id');
            $table->uuid('property_id');
            $table->uuid('unit_id')->nullable();
            TenantSchema::foreign($table, 'amenity_id', 'amenities');
            $this->parents($table);
        });

        $this->tenant('valuations', function (Blueprint $table) {
            $table->uuid('property_id');
            $table->date('valued_on');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('note')->nullable();
            TenantSchema::foreign($table, 'property_id', 'properties');
        });
        DB::statement('alter table valuations add constraint valuations_positive check (amount > 0)');
    }

    public function down(): void
    {
        foreach (['valuations', 'amenity_links', 'amenities', 'photos'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn('status'));
    }

    /** A row belongs to a property, and optionally to one of that property's units. */
    private function parents(Blueprint $table): void
    {
        TenantSchema::foreign($table, 'property_id', 'properties');
        $table->foreign(['organisation_id', 'property_id', 'unit_id'])
            ->references(['organisation_id', 'property_id', 'id'])->on('units')->restrictOnDelete();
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
