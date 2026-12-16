<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hr_departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->foreignId('parent_id')->nullable()->constrained('hr_departments')->nullOnDelete();
            $table->foreignId('hod_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('cost_center', 60)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('hr_designations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('grade', 30)->nullable();
            $table->foreignId('department_id')->nullable()->constrained('hr_departments')->nullOnDelete();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'title']);
        });

        Schema::create('hr_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('city', 80)->nullable();
            $table->string('address', 255)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('hr_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('start_time', 8)->default('09:00');
            $table->string('end_time', 8)->default('18:00');
            $table->unsignedSmallInteger('working_minutes')->default(540);
            $table->unsignedSmallInteger('grace_in_minutes')->default(15);
            $table->unsignedSmallInteger('grace_out_minutes')->default(10);
            $table->unsignedTinyInteger('lates_per_deduction_day')->default(3);
            $table->decimal('ot_weekday_multiplier', 4, 2)->default(1.50);
            $table->decimal('ot_holiday_multiplier', 4, 2)->default(2.00);
            $table->json('weekly_off_days')->nullable(); // e.g. [0] = Sunday, [0, 6] = Sat/Sun
            $table->boolean('is_night_shift')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('hr_holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('holiday_date');
            $table->string('name', 120);
            $table->string('type', 30)->default('PUBLIC'); // PUBLIC, COMPANY, OPTIONAL
            $table->boolean('is_paid')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'holiday_date']);
        });

        Schema::create('hr_leave_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->decimal('annual_quota', 6, 2)->default(0);
            $table->boolean('is_paid')->default(true);
            $table->string('gender_restriction', 10)->nullable(); // FEMALE, MALE, null
            $table->boolean('allow_carry_forward')->default(false);
            $table->decimal('max_carry_forward', 6, 2)->default(0);
            $table->boolean('encashable')->default(false);
            $table->boolean('requires_document')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('hr_warning_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('severity', 20)->default('MODERATE'); // MINOR, MODERATE, MAJOR
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('hr_tax_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('fiscal_year_label', 20)->default('2026-2027')->index();
            $table->unsignedBigInteger('annual_from_minor');
            $table->unsignedBigInteger('annual_to_minor')->nullable(); // null = unlimited upper bracket
            $table->unsignedBigInteger('fixed_tax_minor')->default(0);
            $table->decimal('rate_percent', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('hr_biometric_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('protocol', 30)->default('ZKTECO_BIOTIME');
            $table->string('base_url', 255);
            $table->string('username', 120)->nullable();
            $table->text('password_encrypted')->nullable();
            $table->text('api_token_encrypted')->nullable();
            $table->foreignId('location_id')->nullable()->constrained('hr_locations')->nullOnDelete();
            $table->timestamp('last_synced_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Upgrade employees table into full 360-degree HR Employee Master
        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('company_id')->constrained('users')->nullOnDelete();
            $table->string('photo_path', 255)->nullable()->after('name');
            $table->string('father_or_spouse_name', 150)->nullable()->after('photo_path');
            $table->string('cnic', 30)->nullable()->after('father_or_spouse_name')->index();
            $table->date('cnic_expiry_date')->nullable()->after('cnic');
            $table->date('date_of_birth')->nullable()->after('cnic_expiry_date');
            $table->string('gender', 15)->nullable()->after('date_of_birth'); // MALE, FEMALE, OTHER
            $table->string('marital_status', 20)->nullable()->after('gender');
            $table->string('blood_group', 10)->nullable()->after('marital_status');
            $table->string('personal_email', 150)->nullable()->after('email');
            $table->string('emergency_contact_name', 120)->nullable()->after('phone');
            $table->string('emergency_contact_phone', 50)->nullable()->after('emergency_contact_name');
            $table->text('address')->nullable()->after('emergency_contact_phone');

            $table->foreignId('department_id')->nullable()->after('designation')->constrained('hr_departments')->nullOnDelete();
            $table->foreignId('designation_id')->nullable()->after('department_id')->constrained('hr_designations')->nullOnDelete();
            $table->foreignId('location_id')->nullable()->after('designation_id')->constrained('hr_locations')->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->after('location_id')->constrained('hr_shifts')->nullOnDelete();
            $table->foreignId('reporting_manager_id')->nullable()->after('shift_id')->constrained('employees')->nullOnDelete();
            $table->string('biometric_code', 40)->nullable()->after('reporting_manager_id')->index();

            $table->string('employment_type', 25)->default('PERMANENT')->after('biometric_code'); // PERMANENT, CONTRACT, PROBATION, INTERN
            $table->date('joining_date')->nullable()->after('employment_type')->index();
            $table->date('probation_end_date')->nullable()->after('joining_date');
            $table->date('confirmation_date')->nullable()->after('probation_end_date');
            $table->date('contract_end_date')->nullable()->after('confirmation_date');
            $table->date('exit_date')->nullable()->after('contract_end_date');
            $table->string('status', 25)->default('ACTIVE')->after('exit_date')->index(); // ACTIVE, PROBATION, SUSPENDED, RESIGNED, TERMINATED
            $table->date('status_changed_at')->nullable()->after('status');

            $table->unsignedBigInteger('stipend_minor')->default(0)->after('base_salary_minor');
            $table->string('payment_mode', 20)->default('BANK')->after('stipend_minor'); // BANK, CASH
            $table->string('bank_name', 120)->nullable()->after('payment_mode');
            $table->string('bank_account_title', 150)->nullable()->after('bank_name');
            $table->string('bank_account_number', 60)->nullable()->after('bank_account_title');
            $table->string('iban', 40)->nullable()->after('bank_account_number');
            $table->boolean('tax_exempt')->default(false)->after('iban');
            $table->boolean('eobi_enabled')->default(false)->after('tax_exempt');
            $table->boolean('pf_enabled')->default(false)->after('eobi_enabled');
            $table->decimal('pf_employee_percent', 5, 2)->default(0)->after('pf_enabled');
            $table->decimal('pf_employer_percent', 5, 2)->default(0)->after('pf_employee_percent');
        });

        Schema::create('hr_employee_qualifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('degree', 120);
            $table->string('institution', 180);
            $table->string('major', 120)->nullable();
            $table->unsignedSmallInteger('passing_year')->nullable();
            $table->string('grade_or_cgpa', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('hr_employee_experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('organization', 180);
            $table->string('job_title', 120);
            $table->date('from_date');
            $table->date('to_date')->nullable();
            $table->string('reason_for_leaving', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('hr_employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('document_type', 50); // CNIC, CONTRACT, DEGREE, OFFER_LETTER, EXPERIENCE, OTHER
            $table->string('title', 150);
            $table->string('file_path', 255);
            $table->string('original_filename', 255);
            $table->date('issued_date')->nullable();
            $table->date('expiry_date')->nullable()->index();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('hr_employee_status_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('from_status', 25)->nullable();
            $table->string('to_status', 25);
            $table->date('effective_date');
            $table->string('reason', 255)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_employee_status_logs');
        Schema::dropIfExists('hr_employee_documents');
        Schema::dropIfExists('hr_employee_experiences');
        Schema::dropIfExists('hr_employee_qualifications');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropConstrainedForeignId('department_id');
            $table->dropConstrainedForeignId('designation_id');
            $table->dropConstrainedForeignId('location_id');
            $table->dropConstrainedForeignId('shift_id');
            $table->dropConstrainedForeignId('reporting_manager_id');
            $table->dropColumn([
                'photo_path', 'father_or_spouse_name', 'cnic', 'cnic_expiry_date', 'date_of_birth',
                'gender', 'marital_status', 'blood_group', 'personal_email', 'emergency_contact_name',
                'emergency_contact_phone', 'address', 'biometric_code', 'employment_type', 'joining_date',
                'probation_end_date', 'confirmation_date', 'contract_end_date', 'exit_date', 'status',
                'status_changed_at', 'stipend_minor', 'payment_mode', 'bank_name', 'bank_account_title',
                'bank_account_number', 'iban', 'tax_exempt', 'eobi_enabled', 'pf_enabled',
                'pf_employee_percent', 'pf_employer_percent',
            ]);
        });

        Schema::dropIfExists('hr_biometric_devices');
        Schema::dropIfExists('hr_tax_slabs');
        Schema::dropIfExists('hr_warning_reasons');
        Schema::dropIfExists('hr_leave_types');
        Schema::dropIfExists('hr_holidays');
        Schema::dropIfExists('hr_shifts');
        Schema::dropIfExists('hr_locations');
        Schema::dropIfExists('hr_designations');
        Schema::dropIfExists('hr_departments');
    }
};
