<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_warning_reasons', function (Blueprint $table) {
            if (! Schema::hasColumn('hr_warning_reasons', 'description')) {
                $table->text('description')->nullable()->after('severity');
            }
        });

        Schema::create('hr_employee_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('warning_reason_id')->nullable()->constrained('hr_warning_reasons')->nullOnDelete();
            $table->string('warning_number', 40);
            $table->string('warning_level', 30)->default('FIRST')->index(); // FIRST, SECOND, FINAL_TERMINATION
            $table->string('severity', 20)->default('MODERATE'); // MINOR, MODERATE, MAJOR
            $table->string('subject', 180);
            $table->date('incident_date')->nullable();
            $table->date('issue_date')->index();
            $table->text('description');
            $table->text('corrective_action')->nullable();
            $table->unsignedBigInteger('fine_minor')->default(0);
            $table->foreignId('payroll_adjustment_id')->nullable()->constrained('hr_payroll_adjustments')->nullOnDelete();
            $table->string('status', 25)->default('ISSUED')->index(); // ISSUED, ACKNOWLEDGED, REVOKED
            $table->text('employee_response')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('revoked_reason', 300)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'warning_number']);
            $table->index(['company_id', 'employee_id', 'status'], 'hr_emp_warn_status_idx');
        });

        Schema::create('hr_evaluation_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('hr_departments')->nullOnDelete();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->json('criteria_json'); // [{key, category, title, description, weight, max_score}]
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('hr_performance_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('hr_evaluation_templates')->nullOnDelete();
            $table->foreignId('reviewer_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('evaluation_number', 40);
            $table->string('cycle_label', 80)->index(); // e.g. FY 2026-2027 Annual, Probation Review
            $table->string('review_type', 30)->default('ANNUAL'); // ANNUAL, PROBATION, QUARTERLY, MID_YEAR, PROMOTION
            $table->date('period_from');
            $table->date('period_to');
            $table->date('evaluation_date');
            $table->json('scores_json'); // [{key, category, title, weight, max_score, score, weighted_percent, comment}]
            $table->decimal('overall_score_percent', 6, 2)->default(0);
            $table->string('grade', 30)->default('MEETS_EXPECTATIONS'); // OUTSTANDING, EXCEEDS_EXPECTATIONS, MEETS_EXPECTATIONS, NEEDS_IMPROVEMENT, UNSATISFACTORY
            $table->string('recommended_action', 30)->default('NONE'); // NONE, CONFIRM_PROBATION, SALARY_INCREMENT, PROMOTION, PIP_TRAINING
            $table->text('strengths')->nullable();
            $table->text('improvements')->nullable();
            $table->text('reviewer_comments')->nullable();
            $table->text('employee_comments')->nullable();
            $table->string('status', 20)->default('FINALIZED')->index(); // DRAFT, FINALIZED, ACKNOWLEDGED
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'evaluation_number']);
            $table->index(['company_id', 'employee_id', 'evaluation_date'], 'hr_perf_eval_emp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_performance_evaluations');
        Schema::dropIfExists('hr_evaluation_templates');
        Schema::dropIfExists('hr_employee_warnings');

        Schema::table('hr_warning_reasons', function (Blueprint $table) {
            if (Schema::hasColumn('hr_warning_reasons', 'description')) {
                $table->dropColumn('description');
            }
        });
    }
};
