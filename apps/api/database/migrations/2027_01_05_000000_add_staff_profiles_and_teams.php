<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('job_title', 100)->nullable();
            $table->string('phone', 32)->nullable();
            $table->uuid('branch_id')->nullable();
            TenantSchema::foreign($table, 'branch_id', 'branches');
        });

        TenantSchema::create('teams', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->string('name', 100);
            $table->unique(['organisation_id', 'name']);
        });

        TenantSchema::create('team_members', function (Blueprint $table) {
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            $table->uuid('team_id');
            $table->uuid('membership_id');
            TenantSchema::foreign($table, 'team_id', 'teams');
            TenantSchema::foreign($table, 'membership_id', 'memberships');
            $table->unique(['organisation_id', 'team_id', 'membership_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropForeign(['organisation_id', 'branch_id']);
            $table->dropIndex(['organisation_id', 'branch_id']);
            $table->dropColumn(['job_title', 'phone', 'branch_id']);
        });
    }
};
