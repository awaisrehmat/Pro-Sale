<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_reconciliations')) {
            Schema::create('bank_reconciliations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'br_company_fk')->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years', 'id', 'br_fy_fk')->cascadeOnDelete();
                $table->foreignId('account_id')->constrained('chart_of_accounts', 'id', 'br_account_fk')->restrictOnDelete();
                $table->string('reconciliation_number', 40);
                $table->date('statement_date');
                $table->bigInteger('statement_closing_minor')->default(0);
                $table->bigInteger('book_balance_minor')->default(0);
                $table->bigInteger('cleared_balance_minor')->default(0);
                $table->bigInteger('unreconciled_deposits_minor')->default(0);
                $table->bigInteger('unreconciled_payments_minor')->default(0);
                $table->bigInteger('difference_minor')->default(0);
                $table->string('status', 20)->default('DRAFT'); // DRAFT | FINALIZED
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->constrained('users', 'id', 'br_creator_fk')->restrictOnDelete();
                $table->foreignId('finalized_by')->nullable()->constrained('users', 'id', 'br_finalizer_fk')->nullOnDelete();
                $table->timestamp('finalized_at')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'reconciliation_number'], 'br_company_number_unique');
                $table->index(['company_id', 'account_id', 'statement_date'], 'br_company_acc_date_idx');
            });
        }

        if (! Schema::hasTable('bank_reconciliation_items')) {
            Schema::create('bank_reconciliation_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'bri_company_fk')->cascadeOnDelete();
                $table->foreignId('bank_reconciliation_id')->constrained('bank_reconciliations', 'id', 'bri_rec_fk')->cascadeOnDelete();
                $table->foreignId('ledger_entry_id')->constrained('ledger_entries', 'id', 'bri_entry_fk')->restrictOnDelete();
                $table->date('cleared_date');
                $table->foreignId('cleared_by')->constrained('users', 'id', 'bri_user_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'ledger_entry_id'], 'bri_company_entry_unique');
            });
        }

        if (! Schema::hasTable('system_activity_logs')) {
            Schema::create('system_activity_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->nullable()->constrained('companies', 'id', 'sal_company_fk')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'sal_user_fk')->nullOnDelete();
                $table->string('module', 40); // ACCOUNTING | PROCUREMENT | SALES | HRMS | ADMIN
                $table->string('action', 80);
                $table->string('subject_type', 80)->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->string('subject_label', 120)->nullable();
                $table->string('description', 500);
                $table->string('ip_address', 45)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['company_id', 'module', 'created_at'], 'sal_company_mod_date_idx');
                $table->index(['company_id', 'user_id'], 'sal_company_user_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_activity_logs');
        Schema::dropIfExists('bank_reconciliation_items');
        Schema::dropIfExists('bank_reconciliations');
    }
};
