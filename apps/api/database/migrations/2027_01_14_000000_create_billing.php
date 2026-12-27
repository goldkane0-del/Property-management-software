<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['deposit_returns', 'refunds', 'credit_notes', 'payment_reversals', 'payment_allocations',
        'payments', 'invoice_lines', 'invoices'];

    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->unsignedBigInteger('next_invoice')->default(1);
            $table->unsignedBigInteger('next_receipt')->default(1);
            $table->unsignedBigInteger('next_credit')->default(1);
        });

        $this->tenant('invoices', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->uuid('party_id')->nullable();
            $table->unsignedBigInteger('number');
            $table->string('kind', 16);
            // Held for an owner, or the company's own, when the invoice was issued.
            $table->boolean('managed');
            $table->date('issued_on');
            $table->date('due_on');
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->uuid('source_invoice_id')->nullable();
            TenantSchema::foreign($table, 'property_id', 'properties');
            TenantSchema::foreign($table, 'unit_id', 'units');
            TenantSchema::foreign($table, 'party_id', 'parties');
            $table->unique(['organisation_id', 'books_id', 'number']);
        });
        Schema::table('invoices', fn (Blueprint $table) => TenantSchema::foreign($table, 'source_invoice_id', 'invoices'));
        $this->check('invoices', "kind in ('rent', 'deposit', 'late_fee', 'other') and amount > 0");
        // A charge period, a deposit and a late fee are each billed once.
        DB::statement("create unique index invoices_one_period on invoices (organisation_id, lease_id, period_start) where kind = 'rent'");
        DB::statement("create unique index invoices_one_deposit on invoices (organisation_id, lease_id) where kind = 'deposit'");
        DB::statement("create unique index invoices_one_late_fee on invoices (organisation_id, source_invoice_id) where kind = 'late_fee'");

        $this->tenant('invoice_lines', function (Blueprint $table) {
            $table->uuid('invoice_id');
            $table->string('description', 150);
            $table->bigInteger('net');
            $table->bigInteger('tax')->default(0);
            // Copied from the tax code, so later rate changes leave issued invoices alone.
            $table->string('tax_code', 16)->nullable();
            $table->unsignedInteger('tax_rate_bps')->nullable();
            TenantSchema::foreign($table, 'invoice_id', 'invoices');
        });
        $this->check('invoice_lines', 'net > 0 and tax >= 0');

        $this->tenant('payments', function (Blueprint $table) {
            $this->money($table);
            $table->unsignedBigInteger('number');
            $table->boolean('managed');
            $table->date('received_on');
            $table->string('method', 16);
            $table->string('reference', 100)->nullable();
            $this->keyed($table);
            $table->unique(['organisation_id', 'books_id', 'number']);
        });
        $this->check('payments', "amount > 0 and method in ('cash', 'bank_transfer', 'cheque')");

        $this->tenant('payment_allocations', function (Blueprint $table) {
            $table->uuid('lease_id');
            $table->uuid('payment_id');
            $table->uuid('invoice_id');
            $table->bigInteger('amount');
            $table->date('allocated_on');
            TenantSchema::foreign($table, 'lease_id', 'leases');
            TenantSchema::foreign($table, 'payment_id', 'payments');
            TenantSchema::foreign($table, 'invoice_id', 'invoices');
        });
        $this->check('payment_allocations', 'amount > 0');

        $this->tenant('payment_reversals', function (Blueprint $table) {
            $table->uuid('lease_id');
            $table->uuid('payment_id');
            $table->date('reversed_on');
            $table->string('reason');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'lease_id', 'leases');
            TenantSchema::foreign($table, 'payment_id', 'payments');
            $table->unique(['organisation_id', 'payment_id']);
        });

        $this->tenant('credit_notes', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('invoice_id');
            $table->unsignedBigInteger('number');
            $table->date('issued_on');
            $table->string('reason');
            TenantSchema::foreign($table, 'invoice_id', 'invoices');
            $table->unique(['organisation_id', 'books_id', 'number']);
        });
        $this->check('credit_notes', 'amount > 0');

        $this->tenant('refunds', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('payment_id');
            $table->date('refunded_on');
            $table->string('reason');
            $this->keyed($table);
            TenantSchema::foreign($table, 'payment_id', 'payments');
        });
        $this->check('refunds', 'amount > 0');

        $this->tenant('deposit_returns', function (Blueprint $table) {
            $this->money($table);
            $table->date('returned_on');
            $table->string('reason');
            $this->keyed($table);
        });
        $this->check('deposit_returns', 'amount > 0');

        // Money records are only ever added.
        DB::statement('revoke update, delete, truncate on table '.implode(', ', self::TABLES).' from pms_app');

        // Whatever the application does, an invoice cannot be over-settled or a payment over-used.
        DB::unprepared(<<<'SQL'
            create function billing_lock_lease() returns trigger language plpgsql as $$
            begin
                perform 1 from leases where id = new.lease_id for update;
                return new;
            end $$;

            create function billing_check_limits() returns trigger language plpgsql as $$
            declare row_data jsonb := to_jsonb(new); remaining numeric;
            begin
                if row_data ? 'invoice_id' then
                    select i.amount
                        - coalesce((select sum(a.amount) from payment_allocations a where a.invoice_id = i.id
                            and not exists (select 1 from payment_reversals r where r.payment_id = a.payment_id)), 0)
                        - coalesce((select sum(c.amount) from credit_notes c where c.invoice_id = i.id), 0)
                        into remaining
                        from invoices i where i.id = (row_data->>'invoice_id')::uuid
                            and i.lease_id = (row_data->>'lease_id')::uuid;
                    if remaining is null then
                        raise exception 'billing: the invoice belongs to another lease';
                    elsif remaining < 0 then
                        raise exception 'billing: more than the invoice is being settled';
                    end if;
                end if;
                if row_data ? 'payment_id' then
                    if not exists (select 1 from payments p where p.id = (row_data->>'payment_id')::uuid
                        and p.lease_id = (row_data->>'lease_id')::uuid) then
                        raise exception 'billing: the payment belongs to another lease';
                    end if;
                    if exists (select 1 from payment_reversals r where r.payment_id = (row_data->>'payment_id')::uuid) then
                        raise exception 'billing: the payment has been reversed';
                    end if;
                    if (select p.amount
                            - coalesce((select sum(amount) from payment_allocations where payment_id = p.id), 0)
                            - coalesce((select sum(amount) from refunds where payment_id = p.id), 0)
                        from payments p where p.id = (row_data->>'payment_id')::uuid) < 0 then
                        raise exception 'billing: more than the payment is being used';
                    end if;
                end if;
                return null;
            end $$;

            create function billing_check_reversal() returns trigger language plpgsql as $$
            begin
                if exists (select 1 from refunds where payment_id = new.payment_id) then
                    raise exception 'billing: a refunded payment cannot be reversed';
                end if;
                return new;
            end $$;

            create trigger payment_allocations_lock before insert on payment_allocations
                for each row execute function billing_lock_lease();
            create trigger payment_allocations_limits after insert on payment_allocations
                for each row execute function billing_check_limits();
            create trigger credit_notes_lock before insert on credit_notes
                for each row execute function billing_lock_lease();
            create trigger credit_notes_limits after insert on credit_notes
                for each row execute function billing_check_limits();
            create trigger refunds_lock before insert on refunds
                for each row execute function billing_lock_lease();
            create trigger refunds_limits after insert on refunds
                for each row execute function billing_check_limits();
            create trigger payment_reversals_lock before insert on payment_reversals
                for each row execute function billing_lock_lease();
            create trigger payment_reversals_check before insert on payment_reversals
                for each row execute function billing_check_reversal();
            SQL);
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['billing_lock_lease', 'billing_check_limits', 'billing_check_reversal'] as $function) {
            DB::statement("drop function if exists {$function}()");
        }
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn(['next_invoice', 'next_receipt', 'next_credit']));
    }

    /** Columns every money record shares. */
    private function money(Blueprint $table): void
    {
        $table->uuid('books_id');
        $table->uuid('lease_id');
        $table->char('currency', 3);
        $table->bigInteger('amount');
        $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
        TenantSchema::foreign($table, 'books_id', 'books');
        TenantSchema::foreign($table, 'lease_id', 'leases');
    }

    /** A repeated request with the same key records nothing new. */
    private function keyed(Blueprint $table): void
    {
        $table->uuid('request_key');
        $table->char('request_hash', 64);
        $table->unique(['organisation_id', 'request_key']);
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
