<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_final_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('payroll_session_id')->nullable()->constrained('payroll_sessions')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();

            $table->string('settlement_number', 35);
            $table->string('exit_type', 25)->default('RESIGNATION')->index(); // RESIGNATION, TERMINATION, CONTRACT_END, RETIREMENT
            $table->date('notice_date')->nullable();
            $table->date('last_working_date');
            $table->unsignedSmallInteger('notice_period_days')->default(30);
            $table->unsignedSmallInteger('notice_served_days')->default(30);
            $table->unsignedSmallInteger('notice_shortfall_days')->default(0);
            $table->boolean('waive_notice_shortfall')->default(false);
            $table->unsignedInteger('tenure_days')->default(0);
            $table->text('exit_reason')->nullable();

            // Earnings (minor units = PKR * 100)
            $table->unsignedBigInteger('base_salary_snapshot_minor')->default(0);
            $table->unsignedBigInteger('per_day_rate_minor')->default(0);
            $table->decimal('unpaid_salary_days', 6, 2)->default(0);
            $table->unsignedBigInteger('unpaid_salary_minor')->default(0);
            $table->decimal('encashable_leave_days', 6, 2)->default(0);
            $table->unsignedBigInteger('leave_encashment_minor')->default(0);
            $table->boolean('gratuity_eligible')->default(false);
            $table->decimal('gratuity_years', 6, 2)->default(0);
            $table->unsignedBigInteger('gratuity_minor')->default(0);
            $table->unsignedBigInteger('other_earnings_minor')->default(0);
            $table->unsignedBigInteger('total_earnings_minor')->default(0);

            // Deductions & Recoveries (minor units)
            $table->unsignedBigInteger('loan_recovery_minor')->default(0);
            $table->unsignedBigInteger('notice_shortfall_deduction_minor')->default(0);
            $table->unsignedBigInteger('tax_deduction_minor')->default(0);
            $table->unsignedBigInteger('other_deductions_minor')->default(0);
            $table->unsignedBigInteger('total_deductions_minor')->default(0);

            // Net Settlement & Split Bank/Cash Payout
            $table->unsignedBigInteger('net_payable_minor')->default(0);
            $table->unsignedBigInteger('paid_bank_minor')->default(0);
            $table->unsignedBigInteger('paid_cash_minor')->default(0);
            $table->date('payment_date')->nullable();
            $table->string('payment_reference', 100)->nullable();

            // Lifecycle & GL Links
            $table->string('status', 25)->default('INITIATED')->index(); // INITIATED, APPROVED, PAID, CANCELLED
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->foreignId('payment_gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->json('breakdown_json')->nullable();
            $table->text('notes')->nullable();

            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'settlement_number']);
            $table->index(['company_id', 'employee_id', 'status'], 'hr_final_settle_emp_status_idx');
        });

        Schema::create('hr_exit_clearances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('final_settlement_id')->constrained('hr_final_settlements')->cascadeOnDelete();
            $table->string('department_code', 25); // HOD, IT, ADMIN, FINANCE
            $table->string('title', 140);
            $table->string('checklist_hint', 300)->nullable();
            $table->string('status', 20)->default('PENDING')->index(); // PENDING, CLEARED, WAIVED
            $table->unsignedBigInteger('asset_deduction_minor')->default(0);
            $table->string('remarks', 500)->nullable();
            $table->foreignId('cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();

            $table->unique(['final_settlement_id', 'department_code'], 'hr_exit_clr_settle_dept_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_exit_clearances');
        Schema::dropIfExists('hr_final_settlements');
    }
};
