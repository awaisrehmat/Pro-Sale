<?php

namespace Database\Seeders;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\Services\{
    BankReconciliationService,
    ChartOfAccountsService,
    LedgerReconciliationService,
};
use App\Domain\Procurement\Services\{
    MaterialIssuanceService,
    PurchaseOrderService,
    PurchaseReturnService,
    ReceivingOrderService,
    VendorInvoiceService,
};
use App\Domain\Sales\Services\{SalesReturnService, SalesWorkflowService};
use App\Models\{
    BankReconciliation,
    ChartOfAccount,
    Company,
    Customer,
    Employee,
    FinancialYear,
    HrDepartment,
    MaterialIssuance,
    Product,
    PurchaseOrder,
    PurchaseReturn,
    ReceivingOrder,
    Sale,
    SalesOrder,
    SalesQuotation,
    SalesReturn,
    Supplier,
    User,
    VendorInvoice,
};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Illuminate\Database\Seeder;

/**
 * Idempotent commercial demo seeder populating realistic, 100% GL-reconciled
 * transactions across Procurement (3-Way Match, Returns, Store Issuances),
 * Sales (Quotations, Sales Orders, Invoices, Credit Notes), and Accounting
 * (Bank Reconciliation & Audit Logs) for the primary company.
 */
class EnterpriseDemoSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::where('code', 'MAIN')->first() ?? Company::first();
        if (! $company) {
            return;
        }
        $user = User::where('is_group_admin', true)->first() ?? User::first();
        if (! $user) {
            return;
        }

        app(CompanyContext::class)->set($company);
        $fy = FinancialYear::where('company_id', $company->id)->where('status', 'active')->first();
        if (! $fy) {
            return;
        }
        app(FinancialYearContext::class)->set($fy);
        app(ChartOfAccountsService::class)->ensureSeededForActiveCompany();
        HrFoundationSeeder::seedExtendedDemoEmployees($user);

        $supplier = Supplier::where('is_active', true)->first();
        $customer = Customer::where('is_active', true)->where('is_walk_in', false)->first()
            ?? Customer::where('is_active', true)->first();
        $products = Product::where('is_active', true)->orderBy('id')->take(3)->get();
        $dept = HrDepartment::where('is_active', true)->first();
        $emp = Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->first();

        if (! $supplier || ! $customer || $products->isEmpty()) {
            return;
        }

        $p1 = $products[0];
        $p2 = $products[1] ?? $products[0];

        $today = now()->toDateString();
        $start = $fy->start_date->toDateString();
        $end = $fy->end_date->toDateString();
        $txDate = $today < $start ? $start : ($today > $end ? $end : $today);

        // 1. Procurement 3-Way Match: PO -> GRN -> Vendor Invoice (with small PPV) + Purchase Return
        if (! PurchaseOrder::exists()) {
            $po = app(PurchaseOrderService::class)->create([
                'supplier_id' => $supplier->id,
                'order_date' => $txDate,
                'notes' => 'Commercial replenishment PO for main warehouse',
                'items' => [
                    ['product_id' => $p1->id, 'quantity' => 20, 'unit_price' => max(100, (float) $p1->purchase_price)],
                    ['product_id' => $p2->id, 'quantity' => 15, 'unit_price' => max(100, (float) $p2->purchase_price)],
                ],
            ], $user->id);

            app(PurchaseOrderService::class)->approve($po, $user->id);
            $po->load('items');

            $grn = app(ReceivingOrderService::class)->post([
                'purchase_order_id' => $po->id,
                'received_date' => $txDate,
                'notes' => 'Initial warehouse receipt',
                'items' => [
                    ['purchase_order_item_id' => $po->items[0]->id, 'received_qty' => 16],
                    ['purchase_order_item_id' => $po->items[1]->id, 'received_qty' => 15],
                ],
            ], $user->id);

            $grn->load('items');

            // Vendor Invoice for 10 of 16 units on item 1 (leaves 6 in Open GRNI) with +15/unit PPV
            $unit1 = round($grn->items[0]->po_unit_cost_minor / 100, 2);
            app(VendorInvoiceService::class)->verifyAndPost([
                'receiving_order_id' => $grn->id,
                'supplier_invoice_number' => 'SUP-2026-8841',
                'invoice_date' => $txDate,
                'due_date' => now()->addDays(15)->toDateString(),
                'items' => [
                    ['receiving_order_item_id' => $grn->items[0]->id, 'invoiced_qty' => 10, 'invoice_unit_price' => $unit1 + 15],
                ],
            ], $user->id);
        }

        // 2. Purchase Return (Vendor Debit Note) against posted GRN or Invoice
        if (! PurchaseReturn::exists()) {
            $grn = ReceivingOrder::with('items')->where('status', 'POSTED')->latest('id')->first();
            $retItem = $grn?->items->first(fn ($i) => ((float) $i->received_qty - (float) $i->invoiced_qty - (float) ($i->returned_qty ?? 0)) >= 2);
            if ($grn && $retItem && (float) $retItem->product->current_stock >= 2) {
                app(PurchaseReturnService::class)->post([
                    'return_type' => 'GRN_RETURN',
                    'receiving_order_id' => $grn->id,
                    'return_date' => $txDate,
                    'reason' => '2 cartons rejected during store QA inspection',
                    'items' => [
                        ['receiving_order_item_id' => $retItem->id, 'returned_qty' => 2],
                    ],
                ], $user->id);
            }
        }

        // 3. Store Material Issuance & Partial Return
        if (! MaterialIssuance::exists() && (float) $p1->fresh()->current_stock >= 4) {
            $iss = app(MaterialIssuanceService::class)->issue([
                'issuance_date' => $txDate,
                'department_id' => $dept?->id,
                'employee_id' => $emp?->id,
                'purpose' => 'Branch operations & facility maintenance',
                'reference_no' => 'OPS-2026-01',
                'items' => [
                    ['product_id' => $p1->id, 'issued_qty' => 4],
                ],
            ], $user->id);

            app(MaterialIssuanceService::class)->recordReturn($iss, [
                'return_date' => $txDate,
                'reason' => '1 unused unit returned to central store',
                'items' => [
                    ['material_issuance_item_id' => $iss->items->first()->id, 'returned_qty' => 1],
                ],
            ], $user->id);
        }

        // 4. Sales Quotation -> Sales Order -> Partial Invoice -> Sales Return (Credit Note)
        if (! SalesQuotation::exists() && (float) $p1->fresh()->current_stock >= 6) {
            $salePrice = max(200, (float) $p1->sale_price);
            $q = app(SalesWorkflowService::class)->createQuotation([
                'customer_id' => $customer->id,
                'salesperson_employee_id' => $emp?->id,
                'quotation_date' => $txDate,
                'valid_until' => now()->addDays(14)->toDateString(),
                'payment_terms' => 'Net 15',
                'tax' => 250,
                'send_now' => true,
                'notes' => 'Commercial enterprise supply proposal',
                'items' => [
                    ['product_id' => $p1->id, 'quantity' => 6, 'unit_price' => $salePrice, 'discount' => 0],
                ],
            ], $user->id);

            $so = app(SalesWorkflowService::class)->convertQuotationToOrder($q, [
                'order_date' => $txDate,
                'auto_confirm' => true,
            ], $user->id);

            // Partial invoice 4 of 6 units with PKR 500 bank transfer receipt (leaves 2 pending dispatch!)
            $sale = app(SalesWorkflowService::class)->invoiceOrder($so, [
                'sale_date' => $txDate,
                'paid_amount' => min(500, $salePrice * 2),
                'payment_method' => 'bank_transfer',
                'items' => [
                    ['sales_order_item_id' => $so->items->first()->id, 'invoice_qty' => 4],
                ],
            ], $user->id);

            if (! SalesReturn::exists()) {
                app(SalesReturnService::class)->post([
                    'sale_id' => $sale->id,
                    'return_date' => $txDate,
                    'refund_mode' => 'AR_CREDIT',
                    'reason' => '1 unit returned unopened by customer',
                    'items' => [
                        ['sale_item_id' => $sale->items->first()->id, 'returned_qty' => 1, 'restock' => true],
                    ],
                ], $user->id);
            }

            // Second active SENT quotation for live Sales Pipeline
            app(SalesWorkflowService::class)->createQuotation([
                'customer_id' => $customer->id,
                'salesperson_employee_id' => $emp?->id,
                'quotation_date' => $txDate,
                'valid_until' => now()->addDays(21)->toDateString(),
                'payment_terms' => '50% Advance / 50% Delivery',
                'send_now' => true,
                'notes' => 'Q1 expansion quote awaiting customer approval',
                'items' => [
                    ['product_id' => $p2->id, 'quantity' => 10, 'unit_price' => max(200, (float) $p2->sale_price), 'discount' => 0],
                ],
            ], $user->id);
        }

        // 5. Finalize a Bank Reconciliation Statement for BANK_MAIN matching all posted entries to date
        if (! BankReconciliation::exists()) {
            $bank = ChartOfAccount::where('system_tag', SystemAccountTag::BANK_MAIN->value)->first();
            if ($bank) {
                $ws = app(BankReconciliationService::class)->workspace($bank->id, $txDate);
                $entryIds = collect($ws['unreconciled_entries'])->pluck('ledger_entry_id')->all();
                if (! empty($entryIds)) {
                    $draft = app(BankReconciliationService::class)->saveDraft([
                        'account_id' => $bank->id,
                        'statement_date' => $txDate,
                        'statement_closing_minor' => $ws['book_balance_minor'],
                        'notes' => 'Monthly bank statement reconciled 1:1 with GL',
                        'cleared_entry_ids' => $entryIds,
                    ], $user->id);
                    app(BankReconciliationService::class)->finalize($draft, $user->id, '127.0.0.1');
                }
            }
        }

        // Final invariant check
        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        if (! $recon['healthy']) {
            throw new \RuntimeException('EnterpriseDemoSeeder produced an unhealthy GL state: '.json_encode($recon));
        }
    }
}
