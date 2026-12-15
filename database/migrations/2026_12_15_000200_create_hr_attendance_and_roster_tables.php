<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('is_attendance_exempt')->default(false)->after('biometric_code');
        });

        Schema::create('hr_rosters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->foreignId('default_shift_id')->nullable()->constrained('hr_shifts')->nullOnDelete();
            $table->json('weekly_schedule'); // {mon:{off:false,start:'09:00',end:'18:00'}, ... sun:{off:true,...}}
            $table->unsignedSmallInteger('grace_in_minutes')->default(15);
            $table->unsignedSmallInteger('grace_out_minutes')->default(10);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('hr_roster_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('roster_id')->constrained('hr_rosters')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('effective_from')->index();
            $table->date('effective_to')->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'employee_id', 'is_active'], 'hr_roster_enr_emp_active_idx');
        });

        Schema::create('hr_grace_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedInteger('total_minutes')->default(60);
            $table->unsignedInteger('used_minutes')->default(0);
            $table->unsignedInteger('remaining_minutes')->default(60);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'employee_id', 'year', 'month'], 'hr_gp_company_emp_ym_unique');
        });

        Schema::create('hr_attendance_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('biometric_code', 40)->index();
            $table->foreignId('device_id')->nullable()->constrained('hr_biometric_devices')->nullOnDelete();
            $table->dateTime('punch_time')->index();
            $table->string('punch_direction', 10)->default('AUTO'); // IN, OUT, AUTO
            $table->string('source', 30)->default('MANUAL'); // ZKTECO_BIOTIME, CSV_IMPORT, MANUAL
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'biometric_code', 'punch_time'], 'hr_punch_company_bio_time_unique');
        });

        Schema::create('hr_attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('attendance_date')->index();
            $table->foreignId('roster_id')->nullable()->constrained('hr_rosters')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('hr_shifts')->nullOnDelete();
            $table->string('scheduled_in', 8)->nullable();
            $table->string('scheduled_out', 8)->nullable();
            $table->dateTime('check_in')->nullable();
            $table->dateTime('check_out')->nullable();
            $table->string('check_in_source', 25)->nullable(); // BIOMETRIC, CSV, MANUAL, ADJUSTMENT
            $table->string('check_out_source', 25)->nullable();
            $table->string('status', 10)->default('A')->index(); // P, L, A, LE, H, WO, E, HD
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->unsignedSmallInteger('early_out_minutes')->default(0);
            $table->unsignedSmallInteger('worked_minutes')->default(0);
            $table->unsignedSmallInteger('grace_used_minutes')->default(0);
            $table->unsignedSmallInteger('overtime_minutes')->default(0);
            $table->unsignedSmallInteger('overtime_approved_minutes')->default(0);
            $table->string('overtime_status', 20)->default('NONE')->index(); // NONE, PENDING, APPROVED, REJECTED
            $table->foreignId('overtime_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('overtime_decided_at')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->string('remarks', 255)->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'employee_id', 'attendance_date'], 'hr_att_company_emp_date_unique');
        });

        Schema::create('hr_time_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->date('attendance_date')->index();
            $table->string('adjustment_type', 20)->default('BOTH'); // CHECK_IN, CHECK_OUT, BOTH
            $table->string('requested_check_in', 8)->nullable();
            $table->string('requested_check_out', 8)->nullable();
            $table->string('reason', 255);
            $table->string('manager_status', 20)->default('PENDING')->index(); // PENDING, APPROVED, REJECTED
            $table->foreignId('manager_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manager_at')->nullable();
            $table->string('hr_status', 20)->default('PENDING')->index(); // PENDING, APPROVED, REJECTED
            $table->foreignId('hr_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hr_at')->nullable();
            $table->string('decision_remarks', 255)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_time_adjustments');
        Schema::dropIfExists('hr_attendance_records');
        Schema::dropIfExists('hr_attendance_punches');
        Schema::dropIfExists('hr_grace_periods');
        Schema::dropIfExists('hr_roster_enrollments');
        Schema::dropIfExists('hr_rosters');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('is_attendance_exempt');
        });
    }
};
