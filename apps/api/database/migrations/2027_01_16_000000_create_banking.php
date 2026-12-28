<?php

use App\Support\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['revaluations', 'statement_lines', 'bank_statements', 'distribution_items', 'distributions',
        'payouts', 'fee_transfers', 'management_fees', 'bill_payments', 'bills'];

    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->boolean('two_person_distributions')->default(false);
            $table->boolean('allow_negative_owner_funds')->default(false);
        });

        $this->tenant('bills', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('property_id')->nullable();
            // The expense account, for the company's own bills.
            $table->uuid('account_id')->nullable();
            $table->boolean('managed');
            $table->string('payee');
            $table->string('reference', 100)->nullable();
            $table->string('description');
            $table->date('due_on');
            $table->decimal('rate', 20, 10);
            $table->timestampTz('voided_at')->nullable();
            $this->once($table);
            TenantSchema::foreign($table, 'property_id', 'properties');
            TenantSchema::foreign($table, 'account_id', 'accounts');
        });
        $this->tenant('bill_payments', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('bill_id');
            $this->once($table);
            TenantSchema::foreign($table, 'bill_id', 'bills');
        });
        $this->tenant('management_fees', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('agreement_id');
            $table->uuid('property_id');
            // The month charged for, as its first day.
            $table->date('month');
            $table->bigInteger('basis_amount');
            $table->bigInteger('tax')->default(0);
            $table->timestampTz('reversed_at')->nullable();
            TenantSchema::foreign($table, 'agreement_id', 'management_agreements');
            TenantSchema::foreign($table, 'property_id', 'properties');
        });
        DB::statement('create unique index management_fees_once on management_fees (organisation_id, agreement_id, month, currency) where reversed_at is null');

        $this->tenant('fee_transfers', function (Blueprint $table) {
            $this->money($table);
            $this->once($table);
        });
        $this->tenant('payouts', function (Blueprint $table) {
            $this->money($table);
            $table->string('provider', 16);
            $table->boolean('client_money');
            $table->bigInteger('fee');
            $table->string('fee_bearer', 8);
            $table->uuid('property_id')->nullable();
            $this->once($table);
            TenantSchema::foreign($table, 'property_id', 'properties');
        });
        $this->tenant('distributions', function (Blueprint $table) {
            $this->money($table);
            $table->uuid('property_id');
            $table->string('status', 10);
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $this->once($table);
            TenantSchema::foreign($table, 'property_id', 'properties');
        });
        DB::statement("alter table distributions add constraint distributions_rule check (amount > 0 and status in ('prepared', 'approved', 'cancelled'))");
        $this->tenant('distribution_items', function (Blueprint $table) {
            $table->uuid('distribution_id');
            $table->uuid('owner_id');
            $table->bigInteger('amount');
            TenantSchema::foreign($table, 'distribution_id', 'distributions');
            TenantSchema::foreign($table, 'owner_id', 'owners');
        });
        $this->tenant('bank_statements', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->uuid('account_id');
            $table->char('currency', 3);
            $table->date('statement_date');
            $table->bigInteger('closing_balance');
            $table->timestampTz('reconciled_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'books_id', 'books');
            TenantSchema::foreign($table, 'account_id', 'accounts');
        });
        $this->tenant('statement_lines', function (Blueprint $table) {
            $table->uuid('statement_id');
            $table->date('line_on');
            $table->string('description');
            $table->bigInteger('amount');
            $table->uuid('journal_line_id')->nullable();
            TenantSchema::foreign($table, 'statement_id', 'bank_statements');
            TenantSchema::foreign($table, 'journal_line_id', 'journal_lines');
            // A ledger line clears the bank once.
            $table->unique(['organisation_id', 'journal_line_id']);
        });
        $this->tenant('revaluations', function (Blueprint $table) {
            $table->uuid('books_id');
            $table->date('as_of');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            TenantSchema::foreign($table, 'books_id', 'books');
            $table->unique(['organisation_id', 'books_id', 'as_of']);
        });

        foreach (['bill_payments', 'fee_transfers', 'payouts', 'distribution_items', 'revaluations'] as $table) {
            DB::statement("revoke update, delete, truncate on table {$table} from pms_app");
        }
        foreach (['bills', 'management_fees', 'distributions'] as $table) {
            DB::statement("revoke delete, truncate on table {$table} from pms_app");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn(['two_person_distributions', 'allow_negative_owner_funds']));
    }

    /** An amount of money, on a day, in a set of books. */
    private function money(Blueprint $table): void
    {
        $table->uuid('books_id');
        $table->date('dated_on');
        $table->char('currency', 3);
        $table->bigInteger('amount');
        $table->bigInteger('base_amount');
        $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
        TenantSchema::foreign($table, 'books_id', 'books');
    }

    /** A repeated request records nothing new. */
    private function once(Blueprint $table): void
    {
        $table->uuid('request_key');
        $table->char('request_hash', 64);
        $table->unique(['organisation_id', 'request_key']);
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
