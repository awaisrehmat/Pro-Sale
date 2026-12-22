<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_requisitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('requisition_number', 35);
            $table->string('requisition_type', 20)->default('GOODS')->index(); // GOODS, ASSETS, SERVICES
            $table->foreignId('department_id')->nullable()->constrained('hr_departments')->nullOnDelete();
            $table->foreignId('requested_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->date('requisition_date');
            $table->date('required_by_date')->nullable();
            $table->string('priority', 20)->default('NORMAL')->index(); // NORMAL, URGENT, CRITICAL
            $table->string('status', 25)->default('DRAFT')->index(); // DRAFT, SUBMITTED, HOD_APPROVED, APPROVED, CONVERTED, REJECTED, MERGED
            $table->foreignId('merged_into_requisition_id')->nullable()->constrained('purchase_requisitions')->nullOnDelete();
            $table->unsignedBigInteger('estimated_total_minor')->default(0);
            $table->text('justification')->nullable();
            $table->string('rejection_reason', 400)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('hod_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hod_approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'requisition_number']);
            $table->index(['company_id', 'status', 'requisition_date'], 'pr_comp_status_date_idx');
        });

        Schema::create('purchase_requisition_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('purchase_requisition_id')->constrained('purchase_requisitions')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('item_description', 220);
            $table->string('unit_label', 30)->default('pc');
            $table->decimal('requested_qty', 14, 3);
            $table->unsignedBigInteger('estimated_unit_price_minor')->default(0);
            $table->unsignedBigInteger('estimated_line_total_minor')->default(0);
            $table->string('specs', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->foreignId('purchase_requisition_id')->constrained('purchase_requisitions')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('quotation_number', 35);
            $table->string('supplier_quote_ref', 80)->nullable();
            $table->date('quotation_date');
            $table->date('valid_until')->nullable();
            $table->unsignedSmallInteger('delivery_days')->default(7);
            $table->string('payment_terms', 120)->nullable();
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->boolean('is_lowest_bid')->default(false)->index();
            $table->string('status', 20)->default('RECEIVED')->index(); // RECEIVED, SHORTLISTED, AWARDED, REJECTED
            $table->foreignId('awarded_purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('awarded_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'quotation_number']);
            $table->index(['company_id', 'purchase_requisition_id', 'status'], 'vq_comp_pr_status_idx');
        });

        Schema::create('vendor_quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('vendor_quotation_id')->constrained('vendor_quotations')->cascadeOnDelete();
            $table->foreignId('purchase_requisition_item_id')->nullable()->constrained('purchase_requisition_items')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('item_description', 220);
            $table->decimal('quantity', 14, 3);
            $table->unsignedBigInteger('unit_price_minor')->default(0);
            $table->unsignedBigInteger('line_total_minor')->default(0);
            $table->string('remarks', 250)->nullable();
            $table->timestamps();
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_orders', 'purchase_requisition_id')) {
                $table->foreignId('purchase_requisition_id')->nullable()->after('supplier_id')->constrained('purchase_requisitions')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'vendor_quotation_id')) {
                $table->foreignId('vendor_quotation_id')->nullable()->after('purchase_requisition_id')->constrained('vendor_quotations')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_orders', 'vendor_quotation_id')) {
                $table->dropConstrainedForeignId('vendor_quotation_id');
            }
            if (Schema::hasColumn('purchase_orders', 'purchase_requisition_id')) {
                $table->dropConstrainedForeignId('purchase_requisition_id');
            }
        });

        Schema::dropIfExists('vendor_quotation_items');
        Schema::dropIfExists('vendor_quotations');
        Schema::dropIfExists('purchase_requisition_items');
        Schema::dropIfExists('purchase_requisitions');
    }
};
