<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['journal_lines', 'journal_entries', 'tax_rates', 'tax_codes', 'exchange_rates',
        'accounting_periods', 'posting_rules', 'account_mappings', 'accounts', 'books'];

    public function up(): void
    {
        // One set of books per legal entity. The row also hands out entry numbers.
        $this->tenant('books', function (Blueprint $table) {
            $table->uuid('legal_entity_id');
            $table->char('base_currency', 3);
            $table->unsignedSmallInteger('fiscal_year_start_month')->default(1);
            $table->string('rounding', 16)->default('half_up');
            $table->string('journal_prefix', 8)->default('JE');
            $table->unsignedBigInteger('next_number')->default(1);
            TenantSchema::foreign($table, 'legal_entity_id', 'legal_entities');
            $table->unique(['organisation_id', 'legal_entity_id']);
        });
        $this->check('books', "fiscal_year_start_month between 1 and 12 and rounding in ('half_up', 'half_even')");

        $this->tenant('accounts', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->string('code', 16);
            $table->string('name', 100);
            $table->string('type', 16);
            $table->timestampTz('archived_at')->nullable();
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'code']);
        });
        $this->check('accounts', "type in ('asset', 'liability', 'equity', 'income', 'expense')");

        // Which account plays a role, from a date. Earlier versions stay.
        $this->tenant('account_mappings', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->string('role', 32);
            $table->uuid('account_id');
            $table->date('effective_from');
            TenantSchema::foreign($table, 'books_id', 'books');
            TenantSchema::foreign($table, 'account_id', 'accounts');
            $table->unique(['organisation_id', 'books_id', 'role', 'effective_from']);
        });

        // Overrides of the built-in posting rules.
        $this->tenant('posting_rules', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->string('event', 48);
            $table->string('debit_role', 32);
            $table->string('credit_role', 32);
            $table->date('effective_from');
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'event', 'effective_from']);
        });

        $this->tenant('accounting_periods', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 8)->default('open');
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'starts_on']);
        });
        $this->check('accounting_periods', "ends_on >= starts_on and status in ('open', 'closed')");

        $this->tenant('exchange_rates', function (Blueprint $table) {
            $table->char('from_currency', 3);
            $table->char('to_currency', 3);
            $table->date('rate_date');
            $table->string('type', 8);
            $table->decimal('rate', 20, 10);
            $table->string('source', 64);
            $table->unique(['organisation_id', 'from_currency', 'to_currency', 'rate_date', 'type', 'source']);
        });
        $this->check('exchange_rates', "rate > 0 and from_currency <> to_currency and type in ('spot', 'closing', 'average')");

        $this->tenant('tax_codes', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->string('code', 16);
            $table->string('name', 100);
            $table->string('kind', 16);
            $table->boolean('inclusive')->default(false);
            $table->boolean('compound')->default(false);
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'code']);
        });
        $this->check('tax_codes', "kind in ('standard', 'zero', 'exempt', 'withholding', 'reverse_charge')");

        $this->tenant('tax_rates', function (Blueprint $table) {
            $table->uuid('tax_code_id');
            $table->unsignedInteger('rate_bps');
            $table->date('effective_from');
            TenantSchema::foreign($table, 'tax_code_id', 'tax_codes');
            $table->unique(['organisation_id', 'tax_code_id', 'effective_from']);
        });

        $this->tenant('journal_entries', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->unsignedBigInteger('number');
            $table->date('entry_date');
            $table->string('description');
            $table->string('source_type', 32);
            $table->uuid('source_id');
            $table->string('source_event', 48);
            $table->char('request_hash', 64)->nullable();
            $table->uuid('reversal_of')->nullable();
            $table->string('reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'number']);
            // The same business event can only be posted once.
            $table->unique(['organisation_id', 'books_id', 'source_type', 'source_id', 'source_event']);
            $table->unique(['organisation_id', 'reversal_of']);
        });
        Schema::table('journal_entries', fn (Blueprint $table) => TenantSchema::foreign($table, 'reversal_of', 'journal_entries'));
        // Set by the database: the transaction that wrote the entry, so no line can follow it later.
        DB::statement('alter table journal_entries add column txid bigint not null default txid_current()');

        $this->tenant('journal_lines', function (Blueprint $table) {
            $table->uuid('entry_id');
            $table->uuid('account_id');
            $table->char('currency', 3);
            // Minor units. Debits are positive, credits negative.
            $table->bigInteger('amount');
            $table->bigInteger('base_amount');
            $table->decimal('rate', 20, 10);
            $table->uuid('property_id')->nullable();
            $table->uuid('unit_id')->nullable();
            $table->uuid('lease_id')->nullable();
            $table->uuid('party_id')->nullable();
            TenantSchema::foreign($table, 'entry_id', 'journal_entries');
            TenantSchema::foreign($table, 'account_id', 'accounts');
            TenantSchema::foreign($table, 'property_id', 'properties');
            TenantSchema::foreign($table, 'unit_id', 'units');
            TenantSchema::foreign($table, 'lease_id', 'leases');
            TenantSchema::foreign($table, 'party_id', 'parties');
        });
        $this->check('journal_lines', 'amount <> 0 and rate > 0');

        // Posted records are never changed. Corrections are reversals.
        DB::statement('revoke update, delete, truncate on table journal_entries, journal_lines from pms_app');
        DB::statement('revoke update, delete, truncate on table exchange_rates from pms_app');

        DB::unprepared(<<<'SQL'
            create function ledger_check_period() returns trigger language plpgsql as $$
            begin
                -- Locks the period, so it cannot be closed between this check and the commit.
                perform 1 from accounting_periods
                    where books_id = new.books_id and new.entry_date between starts_on and ends_on
                    for share;
                if exists (select 1 from accounting_periods
                    where books_id = new.books_id and new.entry_date between starts_on and ends_on and status = 'closed') then
                    raise exception 'ledger: the period is closed';
                end if;
                new.txid := txid_current();
                new.created_at := now();
                return new;
            end $$;
            create trigger journal_entries_period before insert on journal_entries
                for each row execute function ledger_check_period();

            create function ledger_check_line() returns trigger language plpgsql as $$
            begin
                if not exists (select 1 from journal_entries where id = new.entry_id and txid = txid_current()) then
                    raise exception 'ledger: lines cannot be added to a posted entry';
                end if;
                return new;
            end $$;
            create trigger journal_lines_same_transaction before insert on journal_lines
                for each row execute function ledger_check_line();

            create function ledger_check_balance() returns trigger language plpgsql as $$
            begin
                if (select count(*) from journal_lines where entry_id = new.id) < 2
                    or exists (select 1 from journal_lines where entry_id = new.id
                        group by currency having sum(amount) <> 0 or sum(base_amount) <> 0) then
                    raise exception 'ledger: the entry does not balance';
                end if;
                return null;
            end $$;
            create constraint trigger journal_entries_balance after insert on journal_entries
                deferrable initially deferred for each row execute function ledger_check_balance();
            SQL);
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['ledger_check_period', 'ledger_check_line', 'ledger_check_balance'] as $function) {
            DB::statement("drop function if exists {$function}()");
        }
    }

    private function check(string $table, string $rule): void
    {
        DB::statement("alter table {$table} add constraint {$table}_rule check ({$rule})");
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
