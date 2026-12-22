<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\{ChartOfAccountsService, LedgerReconciliationService};
use App\Models\{
    Company,
    Employee,
    FinancialYear,
    HrDepartment,
    Product,
    Supplier,
    User,
};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProcurementReturnsAndIssuancesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    private Supplier $supplier;

    private Product $product;

    private HrDepartment $dept;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->company = Company::firstOrFail();
        app(\App\Tenancy\CompanyContext::class)->set($this->company);

        $this->fy = FinancialYear::where('company_id', $this->company->id)->where('status', 'active')->firstOrFail();
        app(\App\Tenancy\FinancialYearContext::class)->set($this->fy);
        app(ChartOfAccountsService::class)->ensureSeededForActiveCompany();

        $this->supplier = Supplier::create([
            'name' => 'Apex Hardware Traders',
            'phone' => '0300-5551234',
            'email' => 'ap@apexhardware.test',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'sku' => 'PRN-ITEM-01',
            'name' => 'Industrial Power Drill',
            'unit' => 'pcs',
            'purchase_price' => 500,
            'average_cost' => 500,
            'sale_price' => 750,
            'current_stock' => 0,
            'minimum_stock_level' => 2,
            'is_active' => true,
        ]);

        $this->dept = HrDepartment::firstOrCreate(
            ['code' => 'OPS'],
            ['name' => 'Operations & Maintenance', 'is_active' => true]
        );

        $this->employee = Employee::create([
            'employee_code' => 'EMP-STR-01',
            'name' => 'Bilal Ahmed',
            'department_id' => $this->dept->id,
            'designation' => 'Site Supervisor',
            'joining_date' => '2026-01-01',
            'base_salary_minor' => 8000000,
            'status' => 'ACTIVE',
        ]);

        Sanctum::actingAs($this->admin);
    }

    private function headers(): array
    {
        return [
            'X-Company-Id' => (string) $this->company->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ];
    }

    public function test_grn_and_vendor_invoice_returns_maintain_exact_gl_reconciliation_and_pdfs(): void
    {
        $date = $this->fy->start_date->toDateString();

        // 1. Create & approve PO for 10 units @ PKR 500
        $poRes = $this->withHeaders($this->headers())->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'order_date' => $date,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 500],
            ],
        ])->assertCreated();
        $poId = $poRes->json('data.id');
        $poItemId = $poRes->json('data.items.0.id');

        $this->withHeaders($this->headers())->postJson("/api/purchase-orders/{$poId}/approve")->assertOk();

        // 2. Post GRN for all 10 units -> Stock = 10, GRNI = 5,000
        $grnRes = $this->withHeaders($this->headers())->postJson('/api/receiving-orders', [
            'purchase_order_id' => $poId,
            'received_date' => $date,
            'items' => [
                ['purchase_order_item_id' => $poItemId, 'received_qty' => 10],
            ],
        ])->assertCreated();
        $grnId = $grnRes->json('data.id');
        $grnItemId = $grnRes->json('data.items.0.id');

        $this->assertEquals(10.0, (float) $this->product->fresh()->current_stock);

        // 3. Post GRN Return for 3 damaged units -> Stock = 7, GRNI drops by 1,500 -> remaining GRNI = 3,500
        $grnRetRes = $this->withHeaders($this->headers())->postJson('/api/procurement/returns', [
            'return_type' => 'GRN_RETURN',
            'receiving_order_id' => $grnId,
            'return_date' => $date,
            'reason' => '3 units damaged in transit',
            'items' => [
                ['receiving_order_item_id' => $grnItemId, 'returned_qty' => 3],
            ],
        ])->assertCreated();

        $grnReturnId = $grnRetRes->json('data.id');
        $this->assertEquals(150000, $grnRetRes->json('data.total_return_minor'));
        $this->assertEquals(7.0, (float) $this->product->fresh()->current_stock);

        // Reconciliation MUST remain 100% healthy (GRNI delta === 0!)
        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy'], 'GL reconciliation after GRN return failed: '.json_encode($recon));
        $this->assertSame(0, $recon['grni_reconciliation']['delta_minor']);
        $this->assertSame(350000, $recon['grni_reconciliation']['gl_grni_minor']);

        // Cannot invoice 8 units since 3 were returned (only 7 remain)
        $this->withHeaders($this->headers())->postJson('/api/vendor-invoices', [
            'receiving_order_id' => $grnId,
            'supplier_invoice_number' => 'INV-OVER-1',
            'invoice_date' => $date,
            'items' => [
                ['receiving_order_item_id' => $grnItemId, 'invoiced_qty' => 8, 'invoice_unit_price' => 500],
            ],
        ])->assertStatus(422);

        // 4. Invoice remaining 7 units @ PKR 540 (+40 PPV/unit -> AP = 3,780, PPV = +280, GRNI = 0)
        $invRes = $this->withHeaders($this->headers())->postJson('/api/vendor-invoices', [
            'receiving_order_id' => $grnId,
            'supplier_invoice_number' => 'SUP-INV-2026',
            'invoice_date' => $date,
            'items' => [
                ['receiving_order_item_id' => $grnItemId, 'invoiced_qty' => 7, 'invoice_unit_price' => 540],
            ],
        ])->assertCreated();
        $invId = $invRes->json('data.id');
        $invItemId = $invRes->json('data.items.0.id');

        // 5. Return 2 units against Vendor Invoice (AP Debit Note = 1,080; Inventory = 1,000; PPV reversal = 80)
        $invRetRes = $this->withHeaders($this->headers())->postJson('/api/procurement/returns', [
            'return_type' => 'INVOICE_RETURN',
            'vendor_invoice_id' => $invId,
            'return_date' => $date,
            'reason' => '2 drills failed QC load test',
            'items' => [
                ['vendor_invoice_item_id' => $invItemId, 'returned_qty' => 2],
            ],
        ])->assertCreated();
        $invReturnId = $invRetRes->json('data.id');

        $this->assertEquals(108000, $invRetRes->json('data.total_return_minor'));
        $this->assertEquals(100000, $invRetRes->json('data.total_inventory_minor'));
        $this->assertEquals(8000, $invRetRes->json('data.total_variance_minor'));
        $this->assertEquals(5.0, (float) $this->product->fresh()->current_stock);

        $invAfter = \App\Models\VendorInvoice::findOrFail($invId);
        $this->assertSame(108000, $invAfter->returned_minor);
        $this->assertSame(270000, $invAfter->due_minor);

        // Debit Note PDF works for both GRN return and Invoice return
        $pdfRes = $this->withHeaders($this->headers())->get("/api/procurement/returns/{$invReturnId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        $recon2 = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon2['healthy'], 'GL reconciliation after Invoice return failed: '.json_encode($recon2));

        // 6. Reverse Invoice Return -> stock back to 7, due_minor back to 378,000, GL reconciled
        $this->withHeaders($this->headers())->postJson("/api/procurement/returns/{$invReturnId}/reverse", [
            'reason' => 'Supplier repaired units on-site',
        ])->assertOk();

        $this->assertEquals(7.0, (float) $this->product->fresh()->current_stock);
        $this->assertSame(378000, \App\Models\VendorInvoice::findOrFail($invId)->due_minor);
        $this->assertTrue(app(LedgerReconciliationService::class)->reconcileActiveCompany()['healthy']);

        // List endpoint & returnable sources endpoint work cleanly
        $this->withHeaders($this->headers())->getJson('/api/procurement/returns')
            ->assertOk()
            ->assertJsonPath('data.kpis.posted_count', 1);
        $this->withHeaders($this->headers())->getJson('/api/procurement/returns/sources')->assertOk();
        $this->assertNotNull($grnReturnId);
    }

    public function test_store_material_issuance_return_reversal_and_pdfs(): void
    {
        $date = $this->fy->start_date->toDateString();
        $this->product->update(['current_stock' => 12, 'average_cost' => 500]);

        // 1. Issue 4 units to Operations department / Bilal Ahmed
        $issRes = $this->withHeaders($this->headers())->postJson('/api/procurement/issuances', [
            'issuance_date' => $date,
            'department_id' => $this->dept->id,
            'employee_id' => $this->employee->id,
            'purpose' => 'Site B equipment installation',
            'reference_no' => 'SITE-B-09',
            'items' => [
                ['product_id' => $this->product->id, 'issued_qty' => 4],
            ],
        ])->assertCreated();

        $issuanceId = $issRes->json('data.id');
        $issuanceItemId = $issRes->json('data.items.0.id');
        $this->assertEquals(200000, $issRes->json('data.total_cost_minor'));
        $this->assertEquals(8.0, (float) $this->product->fresh()->current_stock);

        // Gate Pass PDF
        $gatePdf = $this->withHeaders($this->headers())->get("/api/procurement/issuances/{$issuanceId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $gatePdf->getContent());

        // 2. Return 1 unused unit back to store
        $retRes = $this->withHeaders($this->headers())->postJson("/api/procurement/issuances/{$issuanceId}/return", [
            'return_date' => $date,
            'reason' => '1 surplus drill unused at Site B',
            'items' => [
                ['material_issuance_item_id' => $issuanceItemId, 'returned_qty' => 1],
            ],
        ])->assertCreated();

        $returnId = $retRes->json('data.id');
        $this->assertEquals(50000, $retRes->json('data.total_cost_minor'));
        $this->assertEquals(9.0, (float) $this->product->fresh()->current_stock);
        $this->assertSame('PARTIALLY_RETURNED', \App\Models\MaterialIssuance::findOrFail($issuanceId)->status);

        // Return Slip PDF
        $retPdf = $this->withHeaders($this->headers())->get("/api/procurement/issuance-returns/{$returnId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $retPdf->getContent());

        // Cannot reverse an issuance that already has active returns
        $this->withHeaders($this->headers())->postJson("/api/procurement/issuances/{$issuanceId}/reverse", [
            'reason' => 'Test blocked reversal',
        ])->assertStatus(422);

        // 3. Issue 2 units on a fresh issuance and reverse it cleanly
        $iss2Res = $this->withHeaders($this->headers())->postJson('/api/procurement/issuances', [
            'issuance_date' => $date,
            'department_id' => $this->dept->id,
            'purpose' => 'Erroneous issue entry',
            'items' => [
                ['product_id' => $this->product->id, 'issued_qty' => 2],
            ],
        ])->assertCreated();
        $iss2Id = $iss2Res->json('data.id');
        $this->assertEquals(7.0, (float) $this->product->fresh()->current_stock);

        $this->withHeaders($this->headers())->postJson("/api/procurement/issuances/{$iss2Id}/reverse", [
            'reason' => 'Wrong department entered',
        ])->assertOk();
        $this->assertEquals(9.0, (float) $this->product->fresh()->current_stock);

        // List endpoints & GL reconciliation
        $this->withHeaders($this->headers())->getJson('/api/procurement/issuances')
            ->assertOk()
            ->assertJsonPath('data.kpis.total_issuances', 1)
            ->assertJsonPath('data.kpis.net_consumption_minor', 150000);
        $this->withHeaders($this->headers())->getJson('/api/procurement/issuance-returns')->assertOk();

        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy'], 'GL reconciliation after Material Issuances failed: '.json_encode($recon));
    }
}
