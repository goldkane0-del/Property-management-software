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
        // Lets a document require that its unit belongs to its property.
        Schema::table('units', fn (Blueprint $table) => $table->unique(['organisation_id', 'property_id', 'id']));

        TenantSchema::create('documents', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->uuid('property_id')->nullable();
            $table->uuid('unit_id')->nullable();
            $table->string('category', 32);
            $table->string('title');
            $table->date('expires_on')->nullable();
            $table->timestampTz('archived_at')->nullable();
            TenantSchema::foreign($table, 'property_id', 'properties');
            $table->foreign(['organisation_id', 'property_id', 'unit_id'])
                ->references(['organisation_id', 'property_id', 'id'])->on('units')->restrictOnDelete();
            $table->index(['organisation_id', 'expires_on']);
        });
        DB::statement('alter table documents add constraint documents_unit_needs_property check (unit_id is null or property_id is not null)');

        TenantSchema::create('document_versions', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->uuid('document_id');
            $table->unsignedInteger('number');
            $table->string('file_name');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('storage_key');
            $table->foreignUuid('uploaded_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'document_id', 'documents');
            $table->unique(['organisation_id', 'document_id', 'number']);
        });
        // A stored version is history: it is never rewritten.
        DB::statement('revoke update, delete on table document_versions from pms_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('document_versions');
        Schema::dropIfExists('documents');
        Schema::table('units', fn (Blueprint $table) => $table->dropUnique(['organisation_id', 'property_id', 'id']));
    }
};
