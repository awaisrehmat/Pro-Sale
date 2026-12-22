<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fixed_assets')) {
            Schema::create('fixed_assets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'fa_company_fk')->cascadeOnDelete();
                $table->string('asset_code', 40);
                $table->string('name', 160);
                $table->string('category', 40)->default('OFFICE_EQUIPMENT')->index();
                $table->string('serial_number', 100)->nullable();
                $table->foreignId('department_id')->nullable()->constrained('hr_departments', 'id', 'fa_dept_fk')->nullOnDelete();
                $table->foreignId('location_id')->nullable()->constrained('hr_locations', 'id', 'fa_loc_fk')->nullOnDelete();
                $table->foreignId('custodian_employee_id')->nullable()->constrained('employees', 'id', 'fa_emp_fk')->nullOnDelete();
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers', 'id', 'fa_sup_fk')->nullOnDelete();
                $table->date('acquisition_date');
                $table->date('in_service_date');
                $table->string('funding_source', 30)->default('bank_transfer'); // bank_transfer, cash, card, vendor_credit, opening_balance
                $table->unsignedBigInteger('acquisition_cost_minor');
                $table->unsignedBigInteger('salvage_value_minor')->default(0);
                $table->unsignedSmallInteger('useful_life_months')->default(60);
                $table->string('depreciation_method', 30)->default('STRAIGHT_LINE'); // STRAIGHT_LINE, DECLINING_BALANCE
                $table->decimal('annual_rate_percent', 6, 2)->default(20.00);
                $table->unsignedBigInteger('accumulated_depreciation_minor')->default(0);
                $table->unsignedBigInteger('net_book_value_minor');
                $table->date('last_depreciated_at')->nullable();
                $table->string('status', 25)->default('ACTIVE')->index(); // ACTIVE, FULLY_DEPRECIATED, DISPOSED
                $table->foreignId('acquisition_gl_transaction_id')->nullable()->constrained('transactions', 'id', 'fa_acq_gl_fk')->nullOnDelete();
                $table->string('disposal_type', 25)->nullable(); // SOLD, SCRAPPED, WRITTEN_OFF, LOST_DAMAGED
                $table->date('disposal_date')->nullable();
                $table->unsignedBigInteger('disposal_proceeds_minor')->default(0);
                $table->bigInteger('disposal_gain_loss_minor')->default(0);
                $table->string('disposal_payment_method', 30)->nullable();
                $table->foreignId('disposal_gl_transaction_id')->nullable()->constrained('transactions', 'id', 'fa_disp_gl_fk')->nullOnDelete();
                $table->text('disposal_notes')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fa_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'asset_code'], 'fa_company_code_unique');
                $table->index(['company_id', 'status'], 'fa_company_status_idx');
            });
        }

        if (! Schema::hasTable('fixed_asset_depreciation_runs')) {
            Schema::create('fixed_asset_depreciation_runs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'fadr_company_fk')->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years', 'id', 'fadr_fy_fk')->cascadeOnDelete();
                $table->string('run_number', 40);
                $table->unsignedSmallInteger('period_year');
                $table->unsignedTinyInteger('period_month');
                $table->date('posting_date');
                $table->unsignedInteger('assets_count')->default(0);
                $table->unsignedBigInteger('total_depreciation_minor')->default(0);
                $table->string('status', 20)->default('POSTED')->index(); // POSTED, REVERSED
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions', 'id', 'fadr_gl_fk')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fadr_creator_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'run_number'], 'fadr_company_num_unique');
                $table->index(['company_id', 'period_year', 'period_month'], 'fadr_company_period_idx');
            });
        }

        if (! Schema::hasTable('fixed_asset_depreciation_lines')) {
            Schema::create('fixed_asset_depreciation_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'fadl_company_fk')->cascadeOnDelete();
                $table->foreignId('depreciation_run_id')->constrained('fixed_asset_depreciation_runs', 'id', 'fadl_run_fk')->cascadeOnDelete();
                $table->foreignId('fixed_asset_id')->constrained('fixed_assets', 'id', 'fadl_asset_fk')->cascadeOnDelete();
                $table->unsignedSmallInteger('period_year');
                $table->unsignedTinyInteger('period_month');
                $table->string('method', 30);
                $table->unsignedBigInteger('opening_nbv_minor');
                $table->unsignedBigInteger('depreciation_minor');
                $table->unsignedBigInteger('closing_nbv_minor');
                $table->unsignedBigInteger('accumulated_after_minor');
                $table->string('status', 20)->default('POSTED')->index(); // POSTED, REVERSED
                $table->timestamps();

                $table->index(['company_id', 'fixed_asset_id', 'period_year', 'period_month'], 'fadl_asset_period_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_asset_depreciation_lines');
        Schema::dropIfExists('fixed_asset_depreciation_runs');
        Schema::dropIfExists('fixed_assets');
    }
};
