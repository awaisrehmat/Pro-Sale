<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receiving_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('receiving_order_items', 'returned_qty')) {
                $table->decimal('returned_qty', 14, 3)->default(0)->after('invoiced_qty');
            }
        });

        Schema::table('vendor_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_invoices', 'returned_minor')) {
                $table->bigInteger('returned_minor')->default(0)->after('paid_minor');
            }
        });

        Schema::table('vendor_invoice_items', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_invoice_items', 'returned_qty')) {
                $table->decimal('returned_qty', 14, 3)->default(0)->after('invoiced_qty');
            }
        });

        if (! Schema::hasTable('purchase_returns')) {
            Schema::create('purchase_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years')->cascadeOnDelete();
                $table->string('return_number', 40);
                $table->string('return_type', 24)->default('GRN_RETURN'); // GRN_RETURN | INVOICE_RETURN
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                $table->foreignId('receiving_order_id')->nullable()->constrained('receiving_orders')->nullOnDelete();
                $table->foreignId('vendor_invoice_id')->nullable()->constrained('vendor_invoices')->nullOnDelete();
                $table->date('return_date');
                $table->string('status', 20)->default('POSTED'); // POSTED | REVERSED
                $table->string('reason', 255);
                $table->text('notes')->nullable();
                $table->bigInteger('total_inventory_minor')->default(0);
                $table->bigInteger('total_variance_minor')->default(0);
                $table->bigInteger('total_return_minor')->default(0);
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('reversal_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 255)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'return_number'], 'prn_company_number_unique');
                $table->index(['company_id', 'supplier_id', 'status'], 'prn_company_supplier_status_idx');
                $table->index(['company_id', 'return_date'], 'prn_company_date_idx');
            });
        }

        if (! Schema::hasTable('purchase_return_items')) {
            Schema::create('purchase_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('purchase_return_id')->constrained('purchase_returns')->cascadeOnDelete();
                $table->foreignId('receiving_order_item_id')->nullable()->constrained('receiving_order_items')->nullOnDelete();
                $table->foreignId('vendor_invoice_item_id')->nullable()->constrained('vendor_invoice_items')->nullOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('returned_qty', 14, 3);
                $table->bigInteger('inventory_unit_cost_minor')->default(0);
                $table->bigInteger('vendor_unit_price_minor')->default(0);
                $table->bigInteger('inventory_line_minor')->default(0);
                $table->bigInteger('variance_line_minor')->default(0);
                $table->bigInteger('vendor_line_minor')->default(0);
                $table->string('condition_notes', 255)->nullable();
                $table->timestamps();

                $table->index(['purchase_return_id', 'product_id'], 'prni_return_product_idx');
            });
        }

        if (! Schema::hasTable('material_issuances')) {
            Schema::create('material_issuances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years')->cascadeOnDelete();
                $table->string('issuance_number', 40);
                $table->date('issuance_date');
                $table->foreignId('purchase_requisition_id')->nullable()->constrained('purchase_requisitions')->nullOnDelete();
                $table->foreignId('department_id')->nullable()->constrained('hr_departments')->nullOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->string('purpose', 255);
                $table->string('reference_no', 80)->nullable();
                $table->string('status', 24)->default('POSTED'); // POSTED | PARTIALLY_RETURNED | RETURNED | REVERSED
                $table->bigInteger('total_cost_minor')->default(0);
                $table->bigInteger('returned_cost_minor')->default(0);
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->foreignId('reversal_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 255)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'issuance_number'], 'mis_company_number_unique');
                $table->index(['company_id', 'department_id', 'status'], 'mis_company_dept_status_idx');
                $table->index(['company_id', 'issuance_date'], 'mis_company_date_idx');
            });
        }

        if (! Schema::hasTable('material_issuance_items')) {
            Schema::create('material_issuance_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('material_issuance_id')->constrained('material_issuances')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('issued_qty', 14, 3);
                $table->decimal('returned_qty', 14, 3)->default(0);
                $table->bigInteger('unit_cost_minor')->default(0);
                $table->bigInteger('line_cost_minor')->default(0);
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->index(['material_issuance_id', 'product_id'], 'misi_issuance_product_idx');
            });
        }

        if (! Schema::hasTable('material_issuance_returns')) {
            Schema::create('material_issuance_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years')->cascadeOnDelete();
                $table->string('return_number', 40);
                $table->foreignId('material_issuance_id')->constrained('material_issuances', 'id', 'mir_issuance_fk')->restrictOnDelete();
                $table->date('return_date');
                $table->string('status', 20)->default('POSTED'); // POSTED | REVERSED
                $table->string('reason', 255);
                $table->bigInteger('total_cost_minor')->default(0);
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions', 'id', 'mir_gl_tx_fk')->nullOnDelete();
                $table->foreignId('reversal_transaction_id')->nullable()->constrained('transactions', 'id', 'mir_rev_tx_fk')->nullOnDelete();
                $table->foreignId('created_by')->constrained('users', 'id', 'mir_creator_fk')->restrictOnDelete();
                $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'mir_reverser_fk')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 255)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'return_number'], 'mir_company_number_unique');
                $table->index(['company_id', 'material_issuance_id'], 'mir_company_issuance_idx');
            });
        }

        if (! Schema::hasTable('material_issuance_return_items')) {
            Schema::create('material_issuance_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'miri_company_fk')->cascadeOnDelete();
                $table->foreignId('material_issuance_return_id')->constrained('material_issuance_returns', 'id', 'miri_return_fk')->cascadeOnDelete();
                $table->foreignId('material_issuance_item_id')->constrained('material_issuance_items', 'id', 'miri_issue_item_fk')->restrictOnDelete();
                $table->foreignId('product_id')->constrained('products', 'id', 'miri_product_fk')->restrictOnDelete();
                $table->decimal('returned_qty', 14, 3);
                $table->bigInteger('unit_cost_minor')->default(0);
                $table->bigInteger('line_cost_minor')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('material_issuance_return_items');
        Schema::dropIfExists('material_issuance_returns');
        Schema::dropIfExists('material_issuance_items');
        Schema::dropIfExists('material_issuances');
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');

        Schema::table('vendor_invoice_items', function (Blueprint $table) {
            if (Schema::hasColumn('vendor_invoice_items', 'returned_qty')) {
                $table->dropColumn('returned_qty');
            }
        });

        Schema::table('vendor_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('vendor_invoices', 'returned_minor')) {
                $table->dropColumn('returned_minor');
            }
        });

        Schema::table('receiving_order_items', function (Blueprint $table) {
            if (Schema::hasColumn('receiving_order_items', 'returned_qty')) {
                $table->dropColumn('returned_qty');
            }
        });
    }
};
