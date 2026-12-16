<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_loans', function (Blueprint $table) {
            if (! Schema::hasColumn('employee_loans', 'loan_type')) {
                $table->string('loan_type', 25)->default('LOAN')->after('employee_id')->index(); // LOAN, SALARY_ADVANCE
            }
            if (! Schema::hasColumn('employee_loans', 'repayment_mode')) {
                $table->string('repayment_mode', 20)->default('SALARY')->after('loan_type')->index(); // SALARY, MANUAL, BOTH
            }
            if (! Schema::hasColumn('employee_loans', 'target_period_year')) {
                $table->unsignedSmallInteger('target_period_year')->nullable()->after('repayment_mode');
            }
            if (! Schema::hasColumn('employee_loans', 'target_period_month')) {
                $table->unsignedTinyInteger('target_period_month')->nullable()->after('target_period_year');
            }
            if (! Schema::hasColumn('employee_loans', 'total_repaid_minor')) {
                $table->unsignedBigInteger('total_repaid_minor')->default(0)->after('remaining_minor');
            }
        });

        Schema::create('employee_loan_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->foreignId('employee_loan_id')->constrained('employee_loans')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('repayment_number', 40);
            $table->string('source', 20)->default('MANUAL')->index(); // MANUAL, PAYROLL
            $table->foreignId('payroll_run_id')->nullable()->constrained('payroll_runs')->nullOnDelete();
            $table->foreignId('payroll_item_id')->nullable()->constrained('payroll_items')->nullOnDelete();
            $table->date('repayment_date');
            $table->unsignedBigInteger('amount_minor');
            $table->string('payment_method', 30)->default('cash'); // cash, bank_transfer, card, other, salary_deduction
            $table->string('reference_number', 80)->nullable();
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->string('status', 20)->default('POSTED')->index(); // POSTED, REVERSED
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'repayment_number']);
            $table->index(['company_id', 'employee_loan_id', 'repayment_date'], 'emp_loan_rep_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_loan_repayments');

        Schema::table('employee_loans', function (Blueprint $table) {
            foreach (['total_repaid_minor', 'target_period_month', 'target_period_year', 'repayment_mode', 'loan_type'] as $col) {
                if (Schema::hasColumn('employee_loans', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
