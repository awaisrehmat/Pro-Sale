<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\{SubledgerType, SystemAccountTag};
use App\Domain\Procurement\Services\{PurchaseOrderService, ReceivingOrderService, VendorInvoiceService};
use App\Models\{ChartOfAccount, Company, FinancialYear, Group, LedgerEntry, Product, Supplier, Transaction, User};
use App\Tenancy\CompanyContext;
use App\Tenancy\FinancialYearContext;
use Database\Seeders\{ChartOfAccountsSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ThreeWayProcurementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Supplier $supplier;

    private Product $product;

    private PurchaseOrderService $poService;

    private ReceivingOrderService $grnService;

    private VendorInvoiceService $invoiceService;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'Proc Group', 'code' => 'PRC']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Proc Co', 'code' => 'PRCCO']);
        $this->user = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->user->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);

        $year = FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
        app(FinancialYearContext::class)->set($year);

        ChartOfAccountsSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany();

        $this->supplier = Supplier::create(['name' => 'Global Parts Ltd', 'opening_balance' => 0, 'is_active' => true]);
        $this->product = Product::create([
            'name' => 'Industrial Bearing',
            'sku' => 'BRG-01',
            'unit' => 'pc',
            'purchase_price' => 100,
            'sale_price' => 150,
            'average_cost' => 0,
            'minimum_stock_level' => 5,
            'current_stock' => 0,
            'is_active' => true,
        ]);

        $this->poService = app(PurchaseOrderService::class);
        $this->grnService = app(ReceivingOrderService::class);
        $this->invoiceService = app(VendorInvoiceService::class);
    }

    public function test_three_way_match_exact_price_clears_grni_and_settles_ap(): void
    {
        // Step 1: PO Created & Approved -> Non-posting commitment memo (0 GL rows)
        $po = $this->poService->create([
            'order_date' => '2026-07-10',
            'supplier_id' => $this->supplier->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => '100.00']],
        ], $this->user->id);

        $po = $this->poService->approve($po, $this->user->id);
        $this->assertSame('APPROVED', $po->status);
        $this->assertSame(0, Transaction::count());

        // Step 2: Goods Receipt -> DR Inventory 1000.00 / CR GRNI 1000.00
        $grn = $this->grnService->post([
            'purchase_order_id' => $po->id,
            'received_date' => '2026-07-12',
            'items' => [['purchase_order_item_id' => $po->items->first()->id, 'received_qty' => 10]],
        ], $this->user->id);

        $this->assertSame('RECEIVED', $po->fresh()->status);
        $this->assertEquals(10.0, (float) $this->product->fresh()->current_stock);
        $this->assertEquals(100.0, (float) $this->product->fresh()->average_cost);
        $this->assertSame(100000, $this->accountNet(SystemAccountTag::INVENTORY_ASSET)); // DR 1000.00
        $this->assertSame(-100000, $this->accountNet(SystemAccountTag::GRNI_CLEARING, SubledgerType::VENDOR, $this->supplier->id)); // CR 1000.00

        // Step 3: Vendor Invoice Verified (exact match) -> DR GRNI 1000.00 / CR AP Control 1000.00
        $invoice = $this->invoiceService->verifyAndPost([
            'receiving_order_id' => $grn->id,
            'supplier_invoice_number' => 'SUP-INV-1001',
            'invoice_date' => '2026-07-15',
            'items' => [[
                'receiving_order_item_id' => $grn->items->first()->id,
                'invoiced_qty' => 10,
                'invoice_unit_price' => '100.00',
            ]],
        ], $this->user->id);

        $this->assertSame(0, $invoice->variance_minor);
        $this->assertSame(0, $this->accountNet(SystemAccountTag::GRNI_CLEARING, SubledgerType::VENDOR, $this->supplier->id));
        $this->assertSame(0, $this->accountNet(SystemAccountTag::PURCHASE_PRICE_VARIANCE));
        $this->assertSame(-100000, $this->accountNet(SystemAccountTag::AP_CONTROL, SubledgerType::VENDOR, $this->supplier->id));

        // Step 4: Vendor Payment -> DR AP Control 1000.00 / CR Bank 1000.00
        $this->invoiceService->recordPayment($invoice, [
            'payment_date' => '2026-07-20',
            'amount' => '1000.00',
            'payment_method' => 'bank_transfer',
        ], $this->user->id);

        $this->assertSame(0, $invoice->fresh()->due_minor);
        $this->assertSame(0, $this->accountNet(SystemAccountTag::AP_CONTROL, SubledgerType::VENDOR, $this->supplier->id));
        $this->assertSame(-100000, $this->accountNet(SystemAccountTag::BANK_MAIN));
    }

    public function test_price_variances_route_to_ppv_while_grni_clears_to_zero(): void
    {
        $po = $this->poService->approve($this->poService->create([
            'order_date' => '2026-07-10',
            'supplier_id' => $this->supplier->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => '100.00']],
        ], $this->user->id), $this->user->id);

        $grn = $this->grnService->post([
            'purchase_order_id' => $po->id,
            'received_date' => '2026-07-12',
            'items' => [['purchase_order_item_id' => $po->items->first()->id, 'received_qty' => 10]],
        ], $this->user->id);

        // Split invoicing: 6 units @ 110.00 (+60.00 unfavorable DR PPV), then 4 units @ 95.00 (-20.00 favorable CR PPV)
        $inv1 = $this->invoiceService->verifyAndPost([
            'receiving_order_id' => $grn->id,
            'supplier_invoice_number' => 'SUP-VAR-1',
            'invoice_date' => '2026-07-14',
            'items' => [[
                'receiving_order_item_id' => $grn->items->first()->id,
                'invoiced_qty' => 6,
                'invoice_unit_price' => '110.00',
            ]],
        ], $this->user->id);

        $this->assertSame(6000, $inv1->variance_minor); // +60.00
        $this->assertSame(-40000, $this->accountNet(SystemAccountTag::GRNI_CLEARING, SubledgerType::VENDOR, $this->supplier->id)); // 4 remaining * 100

        $inv2 = $this->invoiceService->verifyAndPost([
            'receiving_order_id' => $grn->id,
            'supplier_invoice_number' => 'SUP-VAR-2',
            'invoice_date' => '2026-07-15',
            'items' => [[
                'receiving_order_item_id' => $grn->items->first()->id,
                'invoiced_qty' => 4,
                'invoice_unit_price' => '95.00',
            ]],
        ], $this->user->id);

        $this->assertSame(-2000, $inv2->variance_minor); // -20.00
        // GRNI is now EXACTLY ZERO!
        $this->assertSame(0, $this->accountNet(SystemAccountTag::GRNI_CLEARING, SubledgerType::VENDOR, $this->supplier->id));
        // Net PPV = +60.00 - 20.00 = +40.00 DR
        $this->assertSame(4000, $this->accountNet(SystemAccountTag::PURCHASE_PRICE_VARIANCE));
        // AP Control = 660 + 380 = 1040.00 CR
        $this->assertSame(-104000, $this->accountNet(SystemAccountTag::AP_CONTROL, SubledgerType::VENDOR, $this->supplier->id));

        // Attempting to over-invoice must be blocked
        $this->expectException(ValidationException::class);
        $this->invoiceService->verifyAndPost([
            'receiving_order_id' => $grn->id,
            'supplier_invoice_number' => 'SUP-OVER',
            'invoice_date' => '2026-07-16',
            'items' => [[
                'receiving_order_item_id' => $grn->items->first()->id,
                'invoiced_qty' => 1,
                'invoice_unit_price' => '100.00',
            ]],
        ], $this->user->id);
    }

    public function test_reversal_sequence_enforces_invoice_before_grn_and_restores_balances(): void
    {
        $po = $this->poService->approve($this->poService->create([
            'order_date' => '2026-07-10',
            'supplier_id' => $this->supplier->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => '50.00']],
        ], $this->user->id), $this->user->id);

        $grn = $this->grnService->post([
            'purchase_order_id' => $po->id,
            'received_date' => '2026-07-11',
            'items' => [['purchase_order_item_id' => $po->items->first()->id, 'received_qty' => 5]],
        ], $this->user->id);

        $invoice = $this->invoiceService->verifyAndPost([
            'receiving_order_id' => $grn->id,
            'supplier_invoice_number' => 'SUP-REV-1',
            'invoice_date' => '2026-07-12',
            'items' => [[
                'receiving_order_item_id' => $grn->items->first()->id,
                'invoiced_qty' => 5,
                'invoice_unit_price' => '50.00',
            ]],
        ], $this->user->id);

        // Cannot reverse GRN while vendor invoice is posted
        try {
            $this->grnService->reverse($grn, 'Wrong receipt', $this->user->id);
            $this->fail('Expected ValidationException when reversing invoiced GRN.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        // Reverse invoice first -> GRNI returns to -250.00, AP returns to 0
        $this->invoiceService->reverse($invoice, 'Duplicate vendor bill', $this->user->id);
        $this->assertSame(0, $this->accountNet(SystemAccountTag::AP_CONTROL, SubledgerType::VENDOR, $this->supplier->id));
        $this->assertSame(-25000, $this->accountNet(SystemAccountTag::GRNI_CLEARING, SubledgerType::VENDOR, $this->supplier->id));

        // Now reverse GRN -> Inventory, GRNI, and stock all return to 0
        $this->grnService->reverse($grn, 'Returned to vendor', $this->user->id);
        $this->assertSame(0, $this->accountNet(SystemAccountTag::INVENTORY_ASSET));
        $this->assertSame(0, $this->accountNet(SystemAccountTag::GRNI_CLEARING, SubledgerType::VENDOR, $this->supplier->id));
        $this->assertEquals(0.0, (float) $this->product->fresh()->current_stock);
    }

    private function accountNet(SystemAccountTag $tag, ?SubledgerType $subType = null, ?int $subId = null): int
    {
        $account = ChartOfAccount::byTag($tag);
        $query = LedgerEntry::where('account_id', $account->id);
        if ($subType !== null) {
            $query->where('subledger_type', $subType->value)->where('subledger_id', $subId);
        }

        return (int) $query->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')->value('net');
    }
}
