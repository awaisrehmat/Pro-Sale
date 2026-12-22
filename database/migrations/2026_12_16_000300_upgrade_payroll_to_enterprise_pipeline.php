<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hr_payroll_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedSmallInteger('period_year')->index();
            $table->unsignedTinyInteger('period_month')->index();
            $table->string('category', 30)->index(); // ALLOWANCE, FUEL, WELFARE, BONUS, ARREARS, STIPEND, FINE, DUES, TAX_HOLDING, OTHER_EARNING, OTHER_DEDUCTION
            $table->string('direction', 15)->index(); // EARNING, DEDUCTION
            $table->string('title', 150);
            $table->unsignedBigInteger('amount_minor');
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_taxable')->default(true);
            $table->string('status', 20)->default('APPROVED')->index(); // PENDING, APPROVED, APPLIED, CANCELLED
            $table->foreignId('applied_payroll_run_id')->nullable()->constrained('payroll_runs')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->string('stage', 30)->default('FINANCE_APPROVED')->after('status')->index(); // GENERATED, HR_APPROVED, FINANCE_APPROVED, DISTRIBUTED, REVERSED
            $table->unsignedBigInteger('total_allowances_minor')->default(0)->after('total_gross_minor');
            $table->unsignedBigInteger('total_overtime_minor')->default(0)->after('total_allowances_minor');
            $table->unsignedBigInteger('total_bonuses_arrears_minor')->default(0)->after('total_overtime_minor');
            $table->unsignedBigInteger('total_attendance_deduction_minor')->default(0)->after('total_bonuses_arrears_minor');
            $table->unsignedBigInteger('total_tax_minor')->default(0)->after('total_loan_deduction_minor');
            $table->unsignedBigInteger('total_eobi_minor')->default(0)->after('total_tax_minor');
            $table->unsignedBigInteger('total_pf_employee_minor')->default(0)->after('total_eobi_minor');
            $table->unsignedBigInteger('total_pf_employer_minor')->default(0)->after('total_pf_employee_minor');
            $table->unsignedBigInteger('total_other_deductions_minor')->default(0)->after('total_pf_employer_minor');
            $table->unsignedBigInteger('total_held_minor')->default(0)->after('total_net_payable_minor');
            $table->foreignId('hr_approved_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('hr_approved_at')->nullable()->after('hr_approved_by');
            $table->foreignId('finance_approved_by')->nullable()->after('hr_approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('finance_approved_at')->nullable()->after('finance_approved_by');
            $table->foreignId('distributed_by')->nullable()->after('finance_approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('distributed_at')->nullable()->after('distributed_by');
            $table->text('notes')->nullable()->after('distributed_at');
        });

        Schema::table('payroll_items', function (Blueprint $table) {
            $table->unsignedBigInteger('base_salary_minor')->default(0)->after('employee_loan_id');
            $table->unsignedBigInteger('stipend_minor')->default(0)->after('base_salary_minor');
            $table->unsignedBigInteger('allowances_minor')->default(0)->after('stipend_minor');
            $table->unsignedBigInteger('fuel_welfare_minor')->default(0)->after('allowances_minor');
            $table->unsignedBigInteger('bonus_arrears_minor')->default(0)->after('fuel_welfare_minor');
            $table->unsignedSmallInteger('overtime_minutes')->default(0)->after('bonus_arrears_minor');
            $table->unsignedBigInteger('overtime_pay_minor')->default(0)->after('overtime_minutes');
            $table->unsignedTinyInteger('absent_days')->default(0)->after('gross_salary_minor');
            $table->unsignedTinyInteger('late_days')->default(0)->after('absent_days');
            $table->unsignedBigInteger('attendance_deduction_minor')->default(0)->after('late_days');
            $table->unsignedBigInteger('tax_deduction_minor')->default(0)->after('loan_deduction_minor');
            $table->unsignedBigInteger('eobi_deduction_minor')->default(0)->after('tax_deduction_minor');
            $table->unsignedBigInteger('pf_employee_minor')->default(0)->after('eobi_deduction_minor');
            $table->unsignedBigInteger('pf_employer_minor')->default(0)->after('pf_employee_minor');
            $table->unsignedBigInteger('other_deductions_minor')->default(0)->after('pf_employer_minor');
            $table->string('payout_status', 20)->default('PENDING')->after('net_salary_minor')->index(); // PENDING, HELD, DISTRIBUTED
            $table->string('payment_mode', 20)->default('BANK')->after('payout_status');
            $table->string('hold_reason', 255)->nullable()->after('payment_mode');
            $table->timestamp('distributed_at')->nullable()->after('hold_reason');
            $table->string('distributed_reference', 80)->nullable()->after('distributed_at');
            $table->foreignId('release_gl_transaction_id')->nullable()->after('distributed_reference')->constrained('transactions')->restrictOnDelete();
            $table->json('breakdown_json')->nullable()->after('release_gl_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('release_gl_transaction_id');
            $table->dropColumn([
                'base_salary_minor', 'stipend_minor', 'allowances_minor', 'fuel_welfare_minor',
                'bonus_arrears_minor', 'overtime_minutes', 'overtime_pay_minor', 'absent_days',
                'late_days', 'attendance_deduction_minor', 'tax_deduction_minor', 'eobi_deduction_minor',
                'pf_employee_minor', 'pf_employer_minor', 'other_deductions_minor', 'payout_status',
                'payment_mode', 'hold_reason', 'distributed_at', 'distributed_reference', 'breakdown_json',
            ]);
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hr_approved_by');
            $table->dropConstrainedForeignId('finance_approved_by');
            $table->dropConstrainedForeignId('distributed_by');
            $table->dropColumn([
                'stage', 'total_allowances_minor', 'total_overtime_minor', 'total_bonuses_arrears_minor',
                'total_attendance_deduction_minor', 'total_tax_minor', 'total_eobi_minor',
                'total_pf_employee_minor', 'total_pf_employer_minor', 'total_other_deductions_minor',
                'total_held_minor', 'hr_approved_at', 'finance_approved_at', 'distributed_at', 'notes',
            ]);
        });

        Schema::dropIfExists('hr_payroll_adjustments');
    }
};
