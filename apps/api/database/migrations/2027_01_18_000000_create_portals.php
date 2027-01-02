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
        // Sign-in for a tenant or an owner. It is not a membership: it grants no staff permission.
        TenantSchema::create('portal_accounts', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $this->subject($table);
            $table->string('status', 12);
            // Owners only, and only when staff say so.
            $table->boolean('sees_tenants')->default(false);
            $table->boolean('can_approve')->default(false);
            $table->unique(['organisation_id', 'user_id', 'tenant_id']);
            $table->unique(['organisation_id', 'user_id', 'owner_id']);
            $table->index('user_id');
        });
        DB::statement("alter table portal_accounts add constraint portal_accounts_rule check (status in ('active', 'suspended') and num_nonnulls(tenant_id, owner_id) = 1)");

        TenantSchema::create('portal_invitations', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $this->subject($table);
            $table->string('email');
            $table->char('token_hash', 64)->unique();
            $table->boolean('sees_tenants')->default(false);
            $table->boolean('can_approve')->default(false);
            $table->foreignUuid('invited_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
        });

        // Nothing is shown in a portal unless staff share it.
        Schema::table('documents', fn (Blueprint $table) => $table->boolean('shared')->default(false));

        DB::statement('create policy own_rows on portal_accounts for select '
            .'using (current_org() is null and user_id = current_app_user())');
        $this->organisationRead('or id in (select organisation_id from portal_accounts where user_id = current_app_user())');
    }

    public function down(): void
    {
        $this->organisationRead('');
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('shared'));
        Schema::dropIfExists('portal_invitations');
        Schema::dropIfExists('portal_accounts');
    }

    private function organisationRead(string $also): void
    {
        DB::statement('drop policy member_read on organisations');
        DB::statement('create policy member_read on organisations for select using (current_org() is null and '
            ."(id in (select organisation_id from memberships where user_id = current_app_user()) {$also}))");
    }

    private function subject(Blueprint $table): void
    {
        $table->uuid('tenant_id')->nullable();
        $table->uuid('owner_id')->nullable();
        TenantSchema::foreign($table, 'tenant_id', 'tenants');
        TenantSchema::foreign($table, 'owner_id', 'owners');
    }
};
