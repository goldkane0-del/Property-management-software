<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BASES = ['invoices', 'payments', 'credit_notes', 'refunds', 'deposit_returns'];

    public function up(): void
    {
        // Every money record keeps its value in the books' currency, at the rate of its day.
        foreach (self::BASES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->bigInteger('base_amount')->nullable();
                if (in_array($name, ['invoices', 'payments'], true)) {
                    $table->decimal('rate', 20, 10)->default(1);
                }
            });
            // Only base-currency records can exist so far, so both values are the same.
            DB::statement("update {$name} set base_amount = amount");
            DB::statement("alter table {$name} alter column base_amount set not null");
        }
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->bigInteger('invoice_base')->nullable();
            $table->bigInteger('payment_base')->nullable();
        });
        DB::statement('update payment_allocations set invoice_base = amount, payment_base = amount');
        DB::statement('alter table payment_allocations alter column invoice_base set not null, alter column payment_base set not null');

        // An exchange difference is a line worth something in base and nothing in its currency.
        DB::statement('alter table journal_lines drop constraint journal_lines_rule');
        DB::statement('alter table journal_lines add constraint journal_lines_rule check ((amount <> 0 or base_amount <> 0) and rate > 0)');

        DB::statement('alter table payments drop constraint payments_rule');
        DB::statement("alter table payments add constraint payments_rule check (amount > 0 and method in ('cash', 'bank_transfer', 'cheque', 'stripe', 'paystack'))");

        // Which company a provider's notification is for. It is read before any company is
        // chosen, so it is global, and it holds no secrets and no money.
        Schema::create('gateway_routes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 16);
            $table->string('external_ref', 64)->nullable()->unique();
            $table->foreignUuid('organisation_id')->constrained('organisations')->cascadeOnDelete();
        });
        DB::statement('revoke update, delete, truncate on table gateway_routes from pms_app');

        $this->tenant('gateway_accounts', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->string('provider', 16);
            $table->string('mode', 4);
            $table->string('external_ref', 64)->nullable();
            // Encrypted with the application key; never sent back to anyone.
            $table->text('secret_key')->nullable();
            $table->text('signing_secret')->nullable();
            $table->boolean('ready')->default(false);
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'provider', 'mode']);
        });
        DB::statement("alter table gateway_accounts add constraint gateway_accounts_rule check (provider in ('stripe', 'paystack') and mode in ('test', 'live'))");

        $this->tenant('checkouts', function (Blueprint $table) {
            $table->uuid('gateway_account_id');
            $table->uuid('lease_id');
            $table->char('currency', 3);
            $table->bigInteger('amount');
            $table->string('email')->nullable();
            $table->string('status', 8);
            $table->string('provider_ref', 128)->nullable();
            $table->text('url')->nullable();
            $table->uuid('payment_id')->nullable();
            $table->string('problem')->nullable();
            $table->uuid('request_key');
            $table->char('request_hash', 64);
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'gateway_account_id', 'gateway_accounts');
            TenantSchema::foreign($table, 'lease_id', 'leases');
            TenantSchema::foreign($table, 'payment_id', 'payments');
            $table->unique(['organisation_id', 'request_key']);
        });
        DB::statement("alter table checkouts add constraint checkouts_rule check (amount > 0 and status in ('pending', 'open', 'paid', 'review', 'failed'))");
        DB::statement('revoke delete, truncate on table checkouts from pms_app');

        $this->tenant('integration_events', function (Blueprint $table) {
            $table->string('provider', 16);
            $table->string('event_id', 128);
            $table->string('type', 64);
            $table->unique(['organisation_id', 'provider', 'event_id']);
        });
        DB::statement('revoke update, delete, truncate on table integration_events from pms_app');
    }

    public function down(): void
    {
        foreach (['integration_events', 'checkouts', 'gateway_accounts', 'gateway_routes'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('payment_allocations', fn (Blueprint $table) => $table->dropColumn(['invoice_base', 'payment_base']));
        foreach (self::BASES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(
                in_array($name, ['invoices', 'payments'], true) ? ['base_amount', 'rate'] : ['base_amount']));
        }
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
