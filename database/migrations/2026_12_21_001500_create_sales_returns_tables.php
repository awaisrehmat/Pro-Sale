<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (! Schema::hasColumn('sales', 'returned_amount')) {
                $table->decimal('returned_amount', 14, 2)->default(0)->after('paid_amount');
            }
        });

        Schema::table('sale_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_items', 'returned_qty')) {
                $table->decimal('returned_qty', 14, 3)->default(0)->after('quantity');
            }
        });

        if (! Schema::hasTable('sales_returns')) {
            Schema::create('sales_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'srn_company_fk')->cascadeOnDelete();
                $table->foreignId('financial_year_id')->constrained('financial_years', 'id', 'srn_fy_fk')->cascadeOnDelete();
                $table->string('return_number', 40);
                $table->foreignId('sale_id')->constrained('sales', 'id', 'srn_sale_fk')->restrictOnDelete();
                $table->foreignId('customer_id')->constrained('customers', 'id', 'srn_customer_fk')->restrictOnDelete();
                $table->date('return_date');
                $table->string('refund_mode', 24)->default('AR_CREDIT'); // AR_CREDIT | CASH_REFUND | BANK_REFUND
                $table->string('status', 20)->default('POSTED'); // POSTED | REVERSED
                $table->string('reason', 255);
                $table->text('notes')->nullable();
                $table->bigInteger('subtotal_minor')->default(0);
                $table->bigInteger('discount_minor')->default(0);
                $table->bigInteger('tax_minor')->default(0);
                $table->bigInteger('total_credit_minor')->default(0);
                $table->bigInteger('total_cogs_minor')->default(0);
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions', 'id', 'srn_gl_tx_fk')->nullOnDelete();
                $table->foreignId('reversal_transaction_id')->nullable()->constrained('transactions', 'id', 'srn_rev_tx_fk')->nullOnDelete();
                $table->foreignId('created_by')->constrained('users', 'id', 'srn_creator_fk')->restrictOnDelete();
                $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'srn_reverser_fk')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reversal_reason', 255)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'return_number'], 'srn_company_number_unique');
                $table->index(['company_id', 'customer_id', 'status'], 'srn_company_customer_status_idx');
                $table->index(['company_id', 'return_date'], 'srn_company_date_idx');
            });
        }

        if (! Schema::hasTable('sales_return_items')) {
            Schema::create('sales_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies', 'id', 'srni_company_fk')->cascadeOnDelete();
                $table->foreignId('sales_return_id')->constrained('sales_returns', 'id', 'srni_return_fk')->cascadeOnDelete();
                $table->foreignId('sale_item_id')->constrained('sale_items', 'id', 'srni_sale_item_fk')->restrictOnDelete();
                $table->foreignId('product_id')->constrained('products', 'id', 'srni_product_fk')->restrictOnDelete();
                $table->decimal('returned_qty', 14, 3);
                $table->bigInteger('unit_price_minor')->default(0);
                $table->bigInteger('line_discount_minor')->default(0);
                $table->bigInteger('line_total_minor')->default(0);
                $table->bigInteger('unit_cost_minor')->default(0);
                $table->bigInteger('cogs_line_minor')->default(0);
                $table->boolean('restock')->default(true);
                $table->timestamps();

                $table->index(['sales_return_id', 'product_id'], 'srni_return_product_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');

        Schema::table('sale_items', function (Blueprint $table) {
            if (Schema::hasColumn('sale_items', 'returned_qty')) {
                $table->dropColumn('returned_qty');
            }
        });

        Schema::table('sales', function (Blueprint $table) {
            if (Schema::hasColumn('sales', 'returned_amount')) {
                $table->dropColumn('returned_amount');
            }
        });
    }
};
