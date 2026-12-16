<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 3-Way Procurement: Purchase Orders (Commitment Memo - Non-Posting)
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('po_number', 40);
            $table->date('order_date')->index();
            $table->date('expected_date')->nullable();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('status', 30)->default('DRAFT')->index(); // DRAFT, APPROVED, PARTIALLY_RECEIVED, RECEIVED, CLOSED, CANCELLED
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'po_number']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('ordered_qty', 15, 3);
            $table->decimal('received_qty', 15, 3)->default(0);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->timestamps();
        });

        // 3-Way Procurement: Goods Receipt (ReceivingOrder -> DR Inventory / CR GRNI)
        Schema::create('receiving_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('grn_number', 40);
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->date('received_date')->index();
            $table->string('status', 20)->default('POSTED')->index(); // POSTED, REVERSED
            $table->unsignedBigInteger('total_cost_minor')->default(0);
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'grn_number']);
        });

        Schema::create('receiving_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('receiving_order_id')->constrained('receiving_orders')->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained('purchase_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('received_qty', 15, 3);
            $table->decimal('invoiced_qty', 15, 3)->default(0);
            $table->unsignedBigInteger('po_unit_cost_minor');
            $table->unsignedBigInteger('line_cost_minor');
            $table->timestamps();
        });

        // 3-Way Procurement: Vendor Invoice (Documents -> DR GRNI + DR/CR PPV / CR AP Control)
        Schema::create('vendor_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('document_number', 40);
            $table->string('supplier_invoice_number', 100);
            $table->foreignId('receiving_order_id')->constrained('receiving_orders')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->date('invoice_date')->index();
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('POSTED')->index(); // POSTED, REVERSED
            $table->unsignedBigInteger('grni_matched_minor')->default(0);
            $table->bigInteger('variance_minor')->default(0); // positive = unfavorable DR PPV, negative = favorable CR PPV
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('grand_total_minor')->default(0);
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->unsignedBigInteger('due_minor')->default(0);
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'document_number']);
            $table->unique(['company_id', 'supplier_id', 'supplier_invoice_number'], 'vi_company_supplier_inv_unique');
        });

        Schema::create('vendor_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_invoice_id')->constrained('vendor_invoices')->cascadeOnDelete();
            $table->foreignId('receiving_order_item_id')->constrained('receiving_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('invoiced_qty', 15, 3);
            $table->unsignedBigInteger('po_unit_cost_minor');
            $table->unsignedBigInteger('invoice_unit_price_minor');
            $table->unsignedBigInteger('grni_matched_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->bigInteger('variance_minor')->default(0);
            $table->timestamps();
        });

        // HR & Payroll / Employee Loans
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('employee_code', 40);
            $table->string('name', 150);
            $table->string('email', 150)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('designation', 100)->nullable();
            $table->unsignedBigInteger('base_salary_minor')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['company_id', 'employee_code']);
        });

        Schema::create('employee_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('loan_number', 40);
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('disbursed_date')->index();
            $table->unsignedBigInteger('principal_minor');
            $table->unsignedBigInteger('installment_minor');
            $table->unsignedBigInteger('remaining_minor');
            $table->string('payment_method', 30)->default('bank_transfer');
            $table->string('status', 20)->default('ACTIVE')->index(); // ACTIVE, SETTLED, REVERSED
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'loan_number']);
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('run_number', 40);
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->date('posting_date')->index();
            $table->string('status', 20)->default('POSTED')->index(); // POSTED, PAID, REVERSED
            $table->unsignedBigInteger('total_gross_minor')->default(0);
            $table->unsignedBigInteger('total_loan_deduction_minor')->default(0);
            $table->unsignedBigInteger('total_net_payable_minor')->default(0);
            $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->foreignId('payment_gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'run_number']);
        });

        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employee_loan_id')->nullable()->constrained('employee_loans')->restrictOnDelete();
            $table->unsignedBigInteger('gross_salary_minor');
            $table->unsignedBigInteger('loan_deduction_minor')->default(0);
            $table->unsignedBigInteger('net_salary_minor');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_items');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('employee_loans');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('vendor_invoice_items');
        Schema::dropIfExists('vendor_invoices');
        Schema::dropIfExists('receiving_order_items');
        Schema::dropIfExists('receiving_orders');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
    }
};
