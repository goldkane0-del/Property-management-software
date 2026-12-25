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
        // Global: a password belongs to the person, not to a company.
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestampTz('created_at')->nullable();
        });

        TenantSchema::create('invitations', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->string('email');
            $table->jsonb('roles');
            $table->char('token_hash', 64)->unique();
            $table->foreignUuid('invited_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
        });
        DB::statement('create unique index invitations_one_open on invitations (organisation_id, lower(email)) '
            .'where accepted_at is null and revoked_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('password_reset_tokens');
    }
};
