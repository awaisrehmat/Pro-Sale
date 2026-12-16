<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hr_leave_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained('hr_leave_types')->cascadeOnDelete();
            $table->unsignedSmallInteger('year')->index();
            $table->decimal('allocated_days', 6, 2)->default(0);
            $table->decimal('carry_forward_days', 6, 2)->default(0);
            $table->decimal('used_days', 6, 2)->default(0);
            $table->decimal('pending_days', 6, 2)->default(0);
            $table->decimal('remaining_days', 6, 2)->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'employee_id', 'leave_type_id', 'year'], 'hr_lb_company_emp_type_year_unique');
        });

        Schema::create('hr_leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('request_number', 40);
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained('hr_leave_types')->restrictOnDelete();
            $table->date('from_date')->index();
            $table->date('to_date')->index();
            $table->boolean('is_half_day')->default(false);
            $table->decimal('total_days', 6, 2);
            $table->string('reason', 500);
            $table->string('attachment_path', 255)->nullable();
            $table->string('hod_status', 20)->default('PENDING')->index(); // PENDING, APPROVED, REJECTED
            $table->foreignId('hod_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hod_at')->nullable();
            $table->string('hr_status', 20)->default('PENDING')->index(); // PENDING, APPROVED, REJECTED
            $table->foreignId('hr_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hr_at')->nullable();
            $table->string('status', 25)->default('PENDING')->index(); // PENDING, HOD_APPROVED, APPROVED, REJECTED, CANCELLED
            $table->string('decision_remarks', 255)->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'request_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_leave_requests');
        Schema::dropIfExists('hr_leave_balances');
    }
};
