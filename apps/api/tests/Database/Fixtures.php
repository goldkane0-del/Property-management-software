<?php

namespace Tests\Database;

use App\Support\Database\TenantSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary tables that exercise the design rules before the real modules exist.
 * The ledger triggers here are prototypes; Stage 5A builds the real ones.
 */
final class Fixtures
{
    public const A = '00000000-0000-7000-8000-00000000000a';

    public const B = '00000000-0000-7000-8000-00000000000b';

    public const UNIT_B = '00000000-0000-7000-8000-0000000000b1';

    public static function up(): void
    {
        self::down();
        DB::setDefaultConnection('migrator');

        TenantSchema::create('fx_units', fn (Blueprint $t) => $t->string('number'));
        TenantSchema::create('fx_leases', function (Blueprint $t) {
            $t->uuid('unit_id');
            $t->date('starts_on');
            $t->date('ends_on');
            TenantSchema::foreign($t, 'unit_id', 'fx_units');
        });
        DB::statement('alter table fx_leases add constraint fx_leases_no_overlap exclude using gist '
            ."(organisation_id with =, unit_id with =, daterange(starts_on, ends_on, '[)') with &&)");
        TenantSchema::create('fx_entries', fn (Blueprint $t) => $t->timestampTz('posted_at', 6)->useCurrent());
        TenantSchema::create('fx_lines', function (Blueprint $t) {
            $t->uuid('entry_id');
            $t->char('currency', 3);
            $t->bigInteger('amount');
            $t->bigInteger('base_amount');
            TenantSchema::foreign($t, 'entry_id', 'fx_entries');
        });

        DB::unprepared(<<<'SQL'
            create function fx_balanced() returns trigger language plpgsql as $$ begin
              if exists (select 1 from fx_lines where entry_id = new.entry_id group by currency having sum(amount) <> 0)
                 or (select sum(base_amount) from fx_lines where entry_id = new.entry_id) <> 0
              then raise exception 'unbalanced entry'; end if; return null; end $$;
            create constraint trigger fx_balanced after insert on fx_lines
              deferrable initially deferred for each row execute function fx_balanced();
            create function fx_frozen() returns trigger language plpgsql as $$
              begin raise exception 'posted records are immutable'; end $$;
            create trigger fx_frozen before update or delete on fx_lines for each row execute function fx_frozen();
            create function fx_no_late_lines() returns trigger language plpgsql as $$ begin
              if (select posted_at from fx_entries where id = new.entry_id) < transaction_timestamp()
              then raise exception 'entry already posted'; end if; return new; end $$;
            create trigger fx_no_late_lines before insert on fx_lines for each row execute function fx_no_late_lines();
            SQL);

        DB::transaction(function () {
            DB::select("select set_config('app.org_id', ?, true)", [self::B]);
            DB::table('fx_units')->insert(['id' => self::UNIT_B, 'organisation_id' => self::B, 'number' => 'B-101']);
        });

        DB::setDefaultConnection('pgsql');
    }

    public static function down(): void
    {
        $schema = Schema::connection('migrator');
        foreach (['fx_lines', 'fx_entries', 'fx_leases', 'fx_units', 'fx_unprotected'] as $table) {
            $schema->dropIfExists($table);
        }
        DB::connection('migrator')->unprepared(
            'drop function if exists fx_balanced(), fx_frozen(), fx_no_late_lines()',
        );
    }
}
