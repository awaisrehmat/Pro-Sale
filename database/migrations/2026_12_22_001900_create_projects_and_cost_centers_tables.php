<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('projects')) {
            Schema::create('projects', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'prj_company_fk')->cascadeOnDelete();
                $table->string('project_code', 40);
                $table->string('name', 160);
                $table->string('project_type', 30)->default('CLIENT_CONTRACT')->index(); // CLIENT_CONTRACT, INTERNAL_CAPEX, OPERATIONAL, REAL_ESTATE, R_AND_D
                $table->foreignId('customer_id')->nullable()->constrained('customers', 'id', 'prj_cust_fk')->nullOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('hr_departments', 'id', 'prj_dept_fk')->nullOnDelete();
                $table->foreignId('manager_employee_id')->nullable()->constrained('employees', 'id', 'prj_mgr_fk')->nullOnDelete();
                $table->foreignId('location_id')->nullable()->constrained('hr_locations', 'id', 'prj_loc_fk')->nullOnDelete();
                $table->date('start_date');
                $table->date('target_end_date')->nullable();
                $table->date('actual_end_date')->nullable();
                $table->unsignedBigInteger('contract_value_minor')->default(0);
                $table->unsignedBigInteger('budget_cost_minor')->default(0);
                $table->unsignedBigInteger('actual_revenue_minor')->default(0);
                $table->unsignedBigInteger('actual_cost_minor')->default(0);
                $table->unsignedTinyInteger('progress_percent')->default(0);
                $table->string('status', 25)->default('ACTIVE')->index(); // PLANNING, ACTIVE, ON_HOLD, COMPLETED, CANCELLED
                $table->text('description')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'prj_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'project_code'], 'prj_company_code_unique');
                $table->index(['company_id', 'status'], 'prj_company_status_idx');
            });
        }

        if (! Schema::hasTable('project_milestones')) {
            Schema::create('project_milestones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'pms_company_fk')->cascadeOnDelete();
                $table->foreignId('project_id')->constrained('projects', 'id', 'pms_prj_fk')->cascadeOnDelete();
                $table->string('title', 160);
                $table->date('due_date')->nullable();
                $table->date('completed_date')->nullable();
                $table->unsignedTinyInteger('weight_percent')->default(25);
                $table->unsignedBigInteger('billing_amount_minor')->default(0);
                $table->string('status', 20)->default('PENDING')->index(); // PENDING, IN_PROGRESS, COMPLETED, BILLED
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions', 'id', 'pms_gl_fk')->nullOnDelete();
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->index(['company_id', 'project_id'], 'pms_company_prj_idx');
            });
        }

        if (! Schema::hasTable('project_entries')) {
            Schema::create('project_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'pen_company_fk')->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years', 'id', 'pen_fy_fk')->cascadeOnDelete();
                $table->foreignId('project_id')->constrained('projects', 'id', 'pen_prj_fk')->cascadeOnDelete();
                $table->string('entry_number', 40);
                $table->string('entry_type', 20)->index(); // COST, REVENUE
                $table->string('category', 30)->default('MATERIAL'); // MATERIAL, LABOR, SUBCONTRACTOR, OVERHEAD, EQUIPMENT, MILESTONE_BILLING, RETAINER, OTHER
                $table->date('entry_date');
                $table->string('description', 300);
                $table->unsignedBigInteger('amount_minor');
                $table->string('payment_method', 30)->default('bank_transfer'); // bank_transfer, cash, ar_invoice, ap_credit
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers', 'id', 'pen_sup_fk')->nullOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('employees', 'id', 'pen_emp_fk')->nullOnDelete();
                $table->string('reference_no', 80)->nullable();
                $table->string('status', 20)->default('POSTED')->index(); // POSTED, REVERSED
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions', 'id', 'pen_gl_fk')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'pen_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'entry_number'], 'pen_company_num_unique');
                $table->index(['company_id', 'project_id', 'entry_type'], 'pen_company_prj_type_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_entries');
        Schema::dropIfExists('project_milestones');
        Schema::dropIfExists('projects');
    }
};
