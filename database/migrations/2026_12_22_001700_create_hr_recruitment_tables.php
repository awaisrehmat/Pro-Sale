<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hr_job_openings')) {
            Schema::create('hr_job_openings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'hjo_company_fk')->cascadeOnDelete();
                $table->string('job_code', 40);
                $table->string('title', 160);
                $table->foreignId('department_id')->nullable()->constrained('hr_departments', 'id', 'hjo_dept_fk')->nullOnDelete();
                $table->foreignId('designation_id')->nullable()->constrained('hr_designations', 'id', 'hjo_desig_fk')->nullOnDelete();
                $table->foreignId('location_id')->nullable()->constrained('hr_locations', 'id', 'hjo_loc_fk')->nullOnDelete();
                $table->foreignId('hiring_manager_id')->nullable()->constrained('employees', 'id', 'hjo_mgr_fk')->nullOnDelete();
                $table->string('employment_type', 25)->default('PERMANENT'); // PERMANENT, CONTRACT, INTERNSHIP, PART_TIME
                $table->unsignedSmallInteger('vacancies')->default(1);
                $table->unsignedSmallInteger('filled_count')->default(0);
                $table->decimal('min_experience_years', 4, 1)->default(0);
                $table->string('education_required', 160)->nullable();
                $table->text('skills_required')->nullable();
                $table->text('description')->nullable();
                $table->unsignedBigInteger('salary_min_minor')->default(0);
                $table->unsignedBigInteger('salary_max_minor')->default(0);
                $table->date('posting_date');
                $table->date('closing_date')->nullable();
                $table->string('status', 20)->default('OPEN')->index(); // OPEN, ON_HOLD, FILLED, CLOSED
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hjo_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'job_code'], 'hjo_company_code_unique');
                $table->index(['company_id', 'status'], 'hjo_company_status_idx');
            });
        }

        if (! Schema::hasTable('hr_candidates')) {
            Schema::create('hr_candidates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'hcd_company_fk')->cascadeOnDelete();
                $table->foreignId('job_opening_id')->constrained('hr_job_openings', 'id', 'hcd_job_fk')->cascadeOnDelete();
                $table->string('candidate_code', 40);
                $table->string('name', 150);
                $table->string('email', 150)->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('cnic', 30)->nullable();
                $table->string('city', 80)->nullable();
                $table->string('source', 30)->default('JOB_PORTAL'); // LINKEDIN, JOB_PORTAL, REFERRAL, WALK_IN, AGENCY, OTHER
                $table->string('qualification', 160)->nullable();
                $table->decimal('experience_years', 4, 1)->default(0);
                $table->string('current_company', 150)->nullable();
                $table->unsignedBigInteger('current_salary_minor')->default(0);
                $table->unsignedBigInteger('expected_salary_minor')->default(0);
                $table->unsignedSmallInteger('notice_period_days')->default(0);
                $table->string('resume_path', 255)->nullable();
                $table->unsignedTinyInteger('rating')->default(0); // 0..5
                $table->string('stage', 25)->default('APPLIED')->index(); // APPLIED, SHORTLISTED, INTERVIEWING, OFFERED, HIRED, REJECTED, WITHDRAWN
                $table->string('round1_status', 20)->default('NOT_SCHEDULED');
                $table->string('round2_status', 20)->default('NOT_SCHEDULED');
                $table->string('round3_status', 20)->default('NOT_SCHEDULED');
                $table->unsignedBigInteger('offered_salary_minor')->default(0);
                $table->unsignedBigInteger('offered_stipend_minor')->default(0);
                $table->date('offered_joining_date')->nullable();
                $table->date('offer_expiry_date')->nullable();
                $table->timestamp('offer_issued_at')->nullable();
                $table->text('offer_notes')->nullable();
                $table->foreignId('hired_employee_id')->nullable()->constrained('employees', 'id', 'hcd_emp_fk')->nullOnDelete();
                $table->timestamp('hired_at')->nullable();
                $table->string('rejection_reason', 255)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hcd_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'candidate_code'], 'hcd_company_code_unique');
                $table->index(['company_id', 'stage'], 'hcd_company_stage_idx');
                $table->index(['company_id', 'job_opening_id'], 'hcd_company_job_idx');
            });
        }

        if (! Schema::hasTable('hr_interviews')) {
            Schema::create('hr_interviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'hin_company_fk')->cascadeOnDelete();
                $table->foreignId('candidate_id')->constrained('hr_candidates', 'id', 'hin_cand_fk')->cascadeOnDelete();
                $table->foreignId('job_opening_id')->constrained('hr_job_openings', 'id', 'hin_job_fk')->cascadeOnDelete();
                $table->unsignedTinyInteger('round_number'); // 1, 2, 3
                $table->string('round_title', 80); // HR Screening, Technical / HOD, Executive Final
                $table->dateTime('scheduled_at')->nullable();
                $table->string('mode', 20)->default('ONSITE'); // ONSITE, VIDEO, PHONE
                $table->string('location_or_link', 255)->nullable();
                $table->foreignId('interviewer_employee_id')->nullable()->constrained('employees', 'id', 'hin_int_fk')->nullOnDelete();
                $table->string('status', 20)->default('SCHEDULED')->index(); // SCHEDULED, PASSED, FAILED, SKIPPED, NO_SHOW
                $table->unsignedTinyInteger('rating')->default(0); // 0..5
                $table->unsignedTinyInteger('technical_score')->default(0); // 0..10
                $table->unsignedTinyInteger('communication_score')->default(0); // 0..10
                $table->unsignedTinyInteger('culture_score')->default(0); // 0..10
                $table->text('feedback')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'hin_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'candidate_id', 'round_number'], 'hin_cand_round_unique');
                $table->index(['company_id', 'status'], 'hin_company_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_interviews');
        Schema::dropIfExists('hr_candidates');
        Schema::dropIfExists('hr_job_openings');
    }
};
