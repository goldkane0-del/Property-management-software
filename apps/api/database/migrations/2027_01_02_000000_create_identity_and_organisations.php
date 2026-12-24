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
        DB::statement(<<<'SQL'
            create function current_app_user() returns uuid language sql stable
            as $$ select nullif(current_setting('app.user_id', true), '')::uuid $$
            SQL);

        // Global: one person has one login across organisations.
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('remember_token', 100)->nullable();
            $table->timestampsTz();
        });
        DB::statement('create unique index users_email_unique on users (lower(email))');

        // The root of each tenant.
        Schema::create('organisations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestampsTz();
        });

        $this->tenant('memberships', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('active');
            $table->unique(['organisation_id', 'user_id']);
            $table->index('user_id');
        });
        DB::statement("alter table memberships add constraint memberships_status check (status in ('active', 'suspended'))");

        $this->tenant('roles', function (Blueprint $table) {
            $table->string('key', 64);
            $table->string('name');
            $table->unique(['organisation_id', 'key']);
        });

        $this->tenant('role_permissions', function (Blueprint $table) {
            $table->uuid('role_id');
            $table->string('permission', 64);
            TenantSchema::foreign($table, 'role_id', 'roles');
            $table->unique(['organisation_id', 'role_id', 'permission']);
        });

        $this->tenant('membership_roles', function (Blueprint $table) {
            $table->uuid('membership_id');
            $table->uuid('role_id');
            TenantSchema::foreign($table, 'membership_id', 'memberships');
            TenantSchema::foreign($table, 'role_id', 'roles');
            $table->unique(['organisation_id', 'membership_id', 'role_id']);
        });

        $this->tenant('branches', function (Blueprint $table) {
            $table->string('name');
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['organisation_id', 'name']);
        });

        $this->tenant('legal_entities', function (Blueprint $table) {
            $table->string('name');
            $table->char('country', 2);
            $table->char('base_currency', 3);
            $table->unique(['organisation_id', 'name']);
        });

        $this->tenant('audit_logs', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 64);
            $table->string('subject_type', 64);
            $table->uuid('subject_id');
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->uuid('request_id')->nullable();
            $table->index(['organisation_id', 'created_at']);
        });
        // Append-only: the application can add and read, never change.
        DB::statement('revoke update, delete on table audit_logs from pms_app');

        TenantSchema::protect('organisations', 'id');

        // Before an organisation is chosen, a user may read their own memberships and those
        // organisations. Both policies are read-only and switch off once a tenant context exists.
        DB::statement('create policy own_rows on memberships for select '
            .'using (current_org() is null and user_id = current_app_user())');
        DB::statement('create policy member_read on organisations for select '
            .'using (current_org() is null and id in (select organisation_id from memberships where user_id = current_app_user()))');
    }

    public function down(): void
    {
        DB::statement('drop policy if exists member_read on organisations');
        foreach (['audit_logs', 'legal_entities', 'branches', 'membership_roles', 'role_permissions', 'roles', 'memberships', 'organisations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('drop function if exists current_app_user()');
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
