<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_fuel_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('petrol_rate_minor')->default(262_00);
            $table->unsignedBigInteger('diesel_rate_minor')->default(270_00);
            $table->unsignedBigInteger('hobc_rate_minor')->default(305_00);
            $table->date('effective_date');
            $table->string('remarks', 255)->nullable();
            $table->boolean('is_current')->default(true)->index();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'is_current', 'effective_date'], 'hr_fuel_rates_cur_idx');
        });

        Schema::create('hr_fuel_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('fuel_type', 20)->default('PETROL')->index(); // PETROL, DIESEL, HOBC
            $table->decimal('monthly_liters', 8, 2)->default(0);
            $table->string('settlement_mode', 30)->default('HYBRID'); // PAYROLL_ALLOWANCE, BILL_REIMBURSEMENT, HYBRID
            $table->string('vehicle_number', 40)->nullable();
            $table->string('vehicle_model', 80)->nullable();
            $table->string('fuel_card_number', 60)->nullable();
            $table->date('effective_date');
            $table->string('status', 20)->default('PENDING')->index(); // PENDING, APPROVED, SUSPENDED
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'employee_id'], 'hr_fuel_allow_comp_emp_uniq');
        });

        Schema::create('hr_fuel_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('payroll_session_id')->nullable()->constrained('payroll_sessions')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('fuel_allowance_id')->nullable()->constrained('hr_fuel_allowances')->nullOnDelete();
            $table->string('bill_number', 35);
            $table->date('bill_date');
            $table->string('fuel_type', 20)->default('PETROL')->index(); // PETROL, DIESEL, HOBC
            $table->unsignedBigInteger('rate_per_liter_minor')->default(0);
            $table->decimal('total_liters', 8, 2)->default(0);
            $table->unsignedBigInteger('total_amount_minor')->default(0);
            $table->decimal('quota_liters_snapshot', 8, 2)->default(0);
            $table->boolean('exceeds_quota')->default(false);
            $table->json('items_json')->nullable();
            $table->text('narration')->nullable();
            $table->string('payout_channel', 20)->nullable(); // PAYROLL, CASH, BANK
            $table->foreignId('payroll_adjustment_id')->nullable()->constrained('hr_payroll_adjustments')->nullOnDelete();
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->string('status', 20)->default('PENDING')->index(); // PENDING, APPROVED, PAID, REJECTED
            $table->string('rejection_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'bill_number']);
            $table->index(['company_id', 'employee_id', 'bill_date'], 'hr_fuel_bills_emp_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_fuel_bills');
        Schema::dropIfExists('hr_fuel_allowances');
        Schema::dropIfExists('hr_fuel_rates');
    }
};
