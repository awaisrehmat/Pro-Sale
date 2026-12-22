<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->nullable()->constrained('financial_years')->nullOnDelete();
            $table->string('code', 30); // e.g. PS-2026-12
            $table->string('name', 60); // e.g. Dec 2026
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('OPEN')->index(); // OPEN, LOCKED, CLOSED
            $table->boolean('is_active')->default(false)->index();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'period_year', 'period_month'], 'payroll_sessions_company_period_uniq');
        });

        foreach ([
            'payroll_runs',
            'hr_payroll_adjustments',
            'employee_loans',
            'employee_loan_repayments',
            'hr_salary_revisions',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'payroll_session_id')) {
                    $table->foreignId('payroll_session_id')
                        ->nullable()
                        ->after('company_id')
                        ->constrained('payroll_sessions')
                        ->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'hr_salary_revisions',
            'employee_loan_repayments',
            'employee_loans',
            'hr_payroll_adjustments',
            'payroll_runs',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (Schema::hasColumn($tableName, 'payroll_session_id')) {
                    $table->dropConstrainedForeignId('payroll_session_id');
                }
            });
        }

        Schema::dropIfExists('payroll_sessions');
    }
};
