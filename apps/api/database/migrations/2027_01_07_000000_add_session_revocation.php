<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Microseconds. A session that signed in before this moment is no longer accepted.
        foreach (['users', 'memberships'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('sessions_revoked_at')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['users', 'memberships'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('sessions_revoked_at'));
        }
    }
};
