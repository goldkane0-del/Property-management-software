<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An unset or reverted setting is an empty string; NULLIF keeps that fail-closed.
        DB::statement(<<<'SQL'
            create function current_org() returns uuid language sql stable
            as $$ select nullif(current_setting('app.org_id', true), '')::uuid $$
            SQL);

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestampTz('failed_at')->useCurrent();
        });

        // Default privileges grant DML on new tables; the migration history is not the app's to change.
        DB::statement('revoke all on table migrations from pms_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
        DB::statement('drop function if exists current_org()');
    }
};
