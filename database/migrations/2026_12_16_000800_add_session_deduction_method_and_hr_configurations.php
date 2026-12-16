<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('payroll_sessions', 'deduction_method')) {
                $table->string('deduction_method', 20)->default('ALL')->after('status'); // NO, ONLY, EXCEPT, ALL
            }
            if (! Schema::hasColumn('payroll_sessions', 'deduction_employee_ids')) {
                $table->json('deduction_employee_ids')->nullable()->after('deduction_method');
            }
            if (! Schema::hasColumn('payroll_sessions', 'attendance_closed_at')) {
                $table->timestamp('attendance_closed_at')->nullable()->after('deduction_employee_ids');
            }
        });

        Schema::create('hr_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('gratuity_start_days')->default(365);
            $table->decimal('max_loan_salary_multiplier', 6, 2)->default(3.00);
            $table->unsignedSmallInteger('max_loan_installments')->default(12);
            $table->unsignedSmallInteger('minutes_per_deduction')->default(180);
            $table->unsignedTinyInteger('late_days_per_deduction')->default(3);
            $table->unsignedSmallInteger('default_annual_leaves')->default(14);
            $table->unsignedSmallInteger('default_sick_leaves')->default(8);
            $table->unsignedSmallInteger('default_casual_leaves')->default(10);
            $table->string('default_deduction_method', 20)->default('ALL'); // NO, ONLY, EXCEPT, ALL
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_configurations');

        Schema::table('payroll_sessions', function (Blueprint $table) {
            foreach (['attendance_closed_at', 'deduction_employee_ids', 'deduction_method'] as $col) {
                if (Schema::hasColumn('payroll_sessions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
