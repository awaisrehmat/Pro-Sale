<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('chart_of_accounts')->restrictOnDelete();
            $table->string('account_code', 32);
            $table->string('name', 150);
            $table->string('description')->nullable();
            $table->string('account_class', 20)->index(); // ASSET, LIABILITY, EQUITY, REVENUE, COGS, EXPENSE
            $table->string('normal_balance', 10); // DEBIT, CREDIT
            $table->unsignedTinyInteger('level')->default(1);
            $table->string('path', 255)->default('/')->index();
            $table->boolean('is_postable')->default(true)->index();
            $table->boolean('is_control_account')->default(false)->index();
            $table->string('required_subledger_type', 20)->nullable(); // VENDOR, CUSTOMER, EMPLOYEE, BANK
            $table->string('system_tag', 60)->nullable();
            $table->string('legacy_account_code', 64)->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'account_code']);
            $table->unique(['company_id', 'system_tag']);
            $table->index(['company_id', 'account_class', 'is_active']);
        });

        Schema::create('fiscal_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('OPEN')->index(); // OPEN, SOFT_CLOSED, LOCKED
            $table->foreignId('soft_closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('soft_closed_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'month']);
            $table->index(['company_id', 'start_date', 'end_date', 'status'], 'fp_company_dates_status_idx');
        });

        Schema::create('posting_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('rule_code', 80);
            $table->string('event_type', 80)->index();
            $table->string('name', 150);
            $table->string('description')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'rule_code']);
        });

        Schema::create('posting_rule_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('posting_rule_id')->constrained('posting_rules')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_order');
            $table->char('entry_type', 1); // D or C
            $table->string('account_system_tag', 60)->nullable();
            $table->foreignId('account_id')->nullable()->constrained('chart_of_accounts')->restrictOnDelete();
            $table->string('amount_key', 60);
            $table->string('subledger_type', 20)->nullable();
            $table->string('subledger_key', 60)->nullable();
            $table->boolean('is_optional')->default(false);
            $table->string('memo_template', 255)->nullable();
            $table->timestamps();

            $table->unique(['posting_rule_id', 'line_order']);
        });

        Schema::create('company_ledger_chains', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_transaction_id')->nullable();
            $table->char('last_entry_hash', 64)->nullable();
            $table->unsignedBigInteger('sequence_no')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->string('journal_number', 40);
            $table->date('posting_date');
            $table->string('event_type', 80)->index();
            $table->string('posting_channel', 20)->default('SYSTEM')->index(); // SYSTEM, MANUAL, REVERSAL, MIGRATION, CLOSING
            $table->string('idempotency_key', 191);
            $table->char('payload_hash', 64);
            $table->string('source_document_type', 80)->nullable();
            $table->unsignedBigInteger('source_document_id')->nullable();
            $table->foreignId('reversal_of_transaction_id')->nullable()->unique()->constrained('transactions')->restrictOnDelete();
            $table->char('currency_code', 3)->default('PKR');
            $table->unsignedBigInteger('total_debit_minor');
            $table->unsignedBigInteger('total_credit_minor');
            $table->string('description', 500)->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('audit_snapshot')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('entry_hash', 64);
            $table->unsignedBigInteger('legacy_transaction_id')->nullable()->index();
            $table->timestamp('posted_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['company_id', 'journal_number']);
            $table->unique(['company_id', 'idempotency_key']);
            $table->index(['company_id', 'posting_date', 'id'], 'tx_company_date_id_idx');
            $table->index(['company_id', 'source_document_type', 'source_document_id'], 'tx_company_source_idx');
            $table->index(['company_id', 'fiscal_period_id'], 'tx_company_period_idx');
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->date('posting_date');
            $table->foreignId('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->char('entry_type', 1); // D or C
            $table->unsignedBigInteger('debit_minor')->default(0);
            $table->unsignedBigInteger('credit_minor')->default(0);
            $table->string('subledger_type', 20)->nullable(); // VENDOR, CUSTOMER, EMPLOYEE, BANK
            $table->unsignedBigInteger('subledger_id')->nullable();
            $table->string('memo', 255)->nullable();
            $table->unsignedBigInteger('legacy_entry_id')->nullable()->index();
            $table->timestamp('created_at')->nullable();

            $table->unique(['transaction_id', 'line_no']);
            $table->index(['company_id', 'account_id', 'posting_date', 'id'], 'le_company_account_date_idx');
            $table->index(['company_id', 'subledger_type', 'subledger_id', 'account_id', 'posting_date'], 'le_company_subledger_idx');
            $table->index(['company_id', 'fiscal_period_id', 'account_id', 'debit_minor', 'credit_minor'], 'le_company_period_bal_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('company_ledger_chains');
        Schema::dropIfExists('posting_rule_lines');
        Schema::dropIfExists('posting_rules');
        Schema::dropIfExists('fiscal_periods');
        Schema::dropIfExists('chart_of_accounts');
    }
};
