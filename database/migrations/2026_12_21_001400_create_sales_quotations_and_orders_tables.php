<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_quotations')) {
            Schema::create('sales_quotations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'sq_company_fk')->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years', 'id', 'sq_fy_fk')->cascadeOnDelete();
                $table->string('quotation_number', 40);
                $table->foreignId('customer_id')->constrained('customers', 'id', 'sq_customer_fk')->restrictOnDelete();
                $table->foreignId('salesperson_employee_id')->nullable()->constrained('employees', 'id', 'sq_emp_fk')->nullOnDelete();
                $table->date('quotation_date');
                $table->date('valid_until')->nullable();
                $table->string('status', 24)->default('DRAFT'); // DRAFT | SENT | ACCEPTED | CONVERTED | REJECTED | EXPIRED
                $table->string('payment_terms', 120)->nullable();
                $table->string('reference_no', 80)->nullable();
                $table->bigInteger('subtotal_minor')->default(0);
                $table->bigInteger('discount_minor')->default(0);
                $table->bigInteger('tax_minor')->default(0);
                $table->bigInteger('grand_total_minor')->default(0);
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('converted_sales_order_id')->nullable();
                $table->unsignedBigInteger('converted_sale_id')->nullable();
                $table->foreignId('created_by')->constrained('users', 'id', 'sq_creator_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'quotation_number'], 'sq_company_number_unique');
                $table->index(['company_id', 'customer_id', 'status'], 'sq_company_customer_status_idx');
                $table->index(['company_id', 'quotation_date'], 'sq_company_date_idx');
            });
        }

        if (! Schema::hasTable('sales_quotation_items')) {
            Schema::create('sales_quotation_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'sqi_company_fk')->cascadeOnDelete();
                $table->foreignId('sales_quotation_id')->constrained('sales_quotations', 'id', 'sqi_quote_fk')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products', 'id', 'sqi_product_fk')->restrictOnDelete();
                $table->string('description', 255)->nullable();
                $table->decimal('quantity', 14, 3);
                $table->bigInteger('unit_price_minor')->default(0);
                $table->bigInteger('discount_minor')->default(0);
                $table->bigInteger('line_total_minor')->default(0);
                $table->timestamps();

                $table->index(['sales_quotation_id', 'product_id'], 'sqi_quote_product_idx');
            });
        }

        if (! Schema::hasTable('sales_orders')) {
            Schema::create('sales_orders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'so_company_fk')->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years', 'id', 'so_fy_fk')->cascadeOnDelete();
                $table->string('order_number', 40);
                $table->foreignId('customer_id')->constrained('customers', 'id', 'so_customer_fk')->restrictOnDelete();
                $table->foreignId('sales_quotation_id')->nullable()->constrained('sales_quotations', 'id', 'so_quote_fk')->nullOnDelete();
                $table->foreignId('salesperson_employee_id')->nullable()->constrained('employees', 'id', 'so_emp_fk')->nullOnDelete();
                $table->date('order_date');
                $table->date('expected_delivery_date')->nullable();
                $table->string('delivery_address', 255)->nullable();
                $table->string('payment_terms', 120)->nullable();
                $table->string('status', 24)->default('DRAFT'); // DRAFT | CONFIRMED | PARTIALLY_INVOICED | INVOICED | CANCELLED
                $table->bigInteger('subtotal_minor')->default(0);
                $table->bigInteger('discount_minor')->default(0);
                $table->bigInteger('tax_minor')->default(0);
                $table->bigInteger('grand_total_minor')->default(0);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->constrained('users', 'id', 'so_creator_fk')->restrictOnDelete();
                $table->foreignId('confirmed_by')->nullable()->constrained('users', 'id', 'so_confirmer_fk')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'order_number'], 'so_company_number_unique');
                $table->index(['company_id', 'customer_id', 'status'], 'so_company_customer_status_idx');
                $table->index(['company_id', 'order_date'], 'so_company_date_idx');
            });
        }

        if (! Schema::hasTable('sales_order_items')) {
            Schema::create('sales_order_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'soi_company_fk')->cascadeOnDelete();
                $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'soi_order_fk')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products', 'id', 'soi_product_fk')->restrictOnDelete();
                $table->decimal('ordered_qty', 14, 3);
                $table->decimal('invoiced_qty', 14, 3)->default(0);
                $table->bigInteger('unit_price_minor')->default(0);
                $table->bigInteger('discount_minor')->default(0);
                $table->bigInteger('line_total_minor')->default(0);
                $table->timestamps();

                $table->index(['sales_order_id', 'product_id'], 'soi_order_product_idx');
            });
        }

        Schema::table('sales', function (Blueprint $table) {
            if (! Schema::hasColumn('sales', 'sales_order_id')) {
                $table->foreignId('sales_order_id')->nullable()->after('customer_id')->constrained('sales_orders', 'id', 'sales_so_fk')->nullOnDelete();
            }
            if (! Schema::hasColumn('sales', 'sales_quotation_id')) {
                $table->foreignId('sales_quotation_id')->nullable()->after('sales_order_id')->constrained('sales_quotations', 'id', 'sales_sq_fk')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (Schema::hasColumn('sales', 'sales_quotation_id')) {
                $table->dropForeign('sales_sq_fk');
                $table->dropColumn('sales_quotation_id');
            }
            if (Schema::hasColumn('sales', 'sales_order_id')) {
                $table->dropForeign('sales_so_fk');
                $table->dropColumn('sales_order_id');
            }
        });

        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('sales_quotation_items');
        Schema::dropIfExists('sales_quotations');
    }
};
