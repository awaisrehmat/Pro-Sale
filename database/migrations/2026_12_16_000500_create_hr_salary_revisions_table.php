<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'last_salary_revised_at')) {
                $table->date('last_salary_revised_at')->nullable()->after('stipend_minor');
            }
            if (! Schema::hasColumn('employees', 'last_increment_minor')) {
                $table->bigInteger('last_increment_minor')->default(0)->after('last_salary_revised_at');
            }
        });

        Schema::create('hr_salary_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('revision_number', 40);
            $table->string('revision_type', 30)->default('ANNUAL_INCREMENT');
            $table->string('change_mode', 20)->default('NEW_SALARY');
            $table->bigInteger('previous_base_minor')->default(0);
            $table->bigInteger('new_base_minor')->default(0);
            $table->bigInteger('increment_minor')->default(0);
            $table->decimal('increment_percent', 8, 2)->default(0);
            $table->bigInteger('previous_stipend_minor')->default(0);
            $table->bigInteger('new_stipend_minor')->default(0);
            $table->bigInteger('per_day_minor')->default(0);
            $table->bigInteger('per_hour_minor')->default(0);
            $table->date('effective_date');
            $table->string('status', 20)->default('APPLIED');
            $table->boolean('is_bulk_batch')->default(false);
            $table->string('batch_code', 40)->nullable();
            $table->string('remarks', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'revision_number']);
            $table->index(['company_id', 'employee_id', 'effective_date'], 'hr_sal_rev_emp_date_idx');
            $table->index(['company_id', 'status', 'effective_date'], 'hr_sal_rev_status_idx');
            $table->index(['company_id', 'batch_code'], 'hr_sal_rev_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_salary_revisions');

        Schema::table('employees', function (Blueprint $table) {
            foreach (['last_increment_minor', 'last_salary_revised_at'] as $col) {
                if (Schema::hasColumn('employees', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
