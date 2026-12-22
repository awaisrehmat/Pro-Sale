<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\ChartOfAccountsService;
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

class ProcurementReportsHubTest extends TestCase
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

        // Deliberate formula-injection prefix in supplier name to verify CSV sanitization
        $this->supplier = Supplier::create([
            'name' => '=SUM(A1:A2) Global Metals',
            'phone' => '0300-7778888',
            'email' => 'sales@globalmetals.test',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'sku' => 'RPT-SKU-01',
            'name' => 'Copper Busbar 10mm',
            'unit' => 'pcs',
            'purchase_price' => 1000,
            'average_cost' => 1000,
            'sale_price' => 1400,
            'current_stock' => 1,
            'minimum_stock_level' => 10, // Triggers LOW stock status
            'is_active' => true,
        ]);

        $this->dept = HrDepartment::firstOrCreate(
            ['code' => 'OPS'],
            ['name' => 'Operations & Maintenance', 'is_active' => true]
        );

        $this->employee = Employee::create([
            'employee_code' => 'EMP-RPT-01',
            'name' => 'Usman Tariq',
            'department_id' => $this->dept->id,
            'designation' => 'Store Lead',
            'joining_date' => '2026-01-01',
            'base_salary_minor' => 9000000,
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

    public function test_all_12_procurement_reports_and_formula_safe_csv_export(): void
    {
        $date = $this->fy->start_date->toDateString();

        // Seed end-to-end supply chain activity across all 12 reports:
        // 1. Purchase Requisition -> Approve
        $prRes = $this->withHeaders($this->headers())->postJson('/api/procurement/requisitions', [
            'requisition_date' => $date,
            'requisition_type' => 'GOODS',
            'department_id' => $this->dept->id,
            'requester_employee_id' => $this->employee->id,
            'priority' => 'URGENT',
            'justification' => 'Panel upgrade requirement',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'item_description' => 'Copper Busbar 10mm',
                    'unit_label' => 'pcs',
                    'requested_qty' => 10,
                    'estimated_unit_price' => 1000,
                ],
            ],
        ])->assertCreated();
        $prId = $prRes->json('data.id');
        $prItemId = $prRes->json('data.items.0.id');

        $this->withHeaders($this->headers())->postJson("/api/procurement/requisitions/{$prId}/transition", ['action' => 'submit'])->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/procurement/requisitions/{$prId}/transition", ['action' => 'hod_approve'])->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/procurement/requisitions/{$prId}/transition", ['action' => 'approve'])->assertOk();

        // 2. Vendor Quotation -> Award into PO (10 units @ PKR 1,000)
        $qRes = $this->withHeaders($this->headers())->postJson('/api/procurement/quotations', [
            'purchase_requisition_id' => $prId,
            'supplier_id' => $this->supplier->id,
            'quotation_date' => $date,
            'delivery_days' => 5,
            'payment_terms' => 'Net 30',
            'items' => [
                [
                    'purchase_requisition_item_id' => $prItemId,
                    'product_id' => $this->product->id,
                    'item_description' => 'Copper Busbar 10mm',
                    'quantity' => 10,
                    'unit_price' => 1000,
                ],
            ],
        ])->assertCreated();
        $quoteId = $qRes->json('data.id');

        $awardRes = $this->withHeaders($this->headers())->postJson("/api/procurement/quotations/{$quoteId}/award", [
            'create_po' => true,
            'auto_approve_po' => true,
            'order_date' => $date,
        ])->assertOk();
        $poId = $awardRes->json('data.awarded_purchase_order_id');
        $poItemId = \App\Models\PurchaseOrder::findOrFail($poId)->items()->firstOrFail()->id;

        // 3. Partial GRN for 8 of 10 units (leaves 2 pending backorder!)
        $grnRes = $this->withHeaders($this->headers())->postJson('/api/receiving-orders', [
            'purchase_order_id' => $poId,
            'received_date' => $date,
            'items' => [['purchase_order_item_id' => $poItemId, 'received_qty' => 8]],
        ])->assertCreated();
        $grnId = $grnRes->json('data.id');
        $grnItemId = $grnRes->json('data.items.0.id');

        // 4. Vendor Invoice for 5 of 8 units @ PKR 1,050 (+50 PPV/unit -> leaves 3 in Open GRNI!)
        $invRes = $this->withHeaders($this->headers())->postJson('/api/vendor-invoices', [
            'receiving_order_id' => $grnId,
            'supplier_invoice_number' => 'GM-9001',
            'invoice_date' => $date,
            'due_date' => $date,
            'items' => [['receiving_order_item_id' => $grnItemId, 'invoiced_qty' => 5, 'invoice_unit_price' => 1050]],
        ])->assertCreated();
        $invId = $invRes->json('data.id');
        $invItemId = $invRes->json('data.items.0.id');

        // 5. Purchase Return of 1 unit against Vendor Invoice
        $this->withHeaders($this->headers())->postJson('/api/procurement/returns', [
            'return_type' => 'INVOICE_RETURN',
            'vendor_invoice_id' => $invId,
            'return_date' => $date,
            'reason' => 'Bent copper bar',
            'items' => [['vendor_invoice_item_id' => $invItemId, 'returned_qty' => 1]],
        ])->assertCreated();

        // 6. Store Material Issuance (3 units) + Issuance Return (1 unit)
        $issRes = $this->withHeaders($this->headers())->postJson('/api/procurement/issuances', [
            'issuance_date' => $date,
            'department_id' => $this->dept->id,
            'employee_id' => $this->employee->id,
            'purpose' => 'Main panel assembly',
            'items' => [['product_id' => $this->product->id, 'issued_qty' => 3]],
        ])->assertCreated();
        $issId = $issRes->json('data.id');
        $issItemId = $issRes->json('data.items.0.id');

        $this->withHeaders($this->headers())->postJson("/api/procurement/issuances/{$issId}/return", [
            'return_date' => $date,
            'reason' => 'Unused spare returned',
            'items' => [['material_issuance_item_id' => $issItemId, 'returned_qty' => 1]],
        ])->assertCreated();

        // Verify Meta endpoint returns all 12 catalog items
        $metaRes = $this->withHeaders($this->headers())->getJson('/api/procurement/reports/meta')->assertOk();
        $catalog = $metaRes->json('data.catalog');
        $this->assertCount(12, $catalog);

        // Execute all 12 reports and verify each returns rows + summary + columns
        foreach ($catalog as $entry) {
            $key = $entry['key'];
            $res = $this->withHeaders($this->headers())->getJson("/api/procurement/reports/{$key}")->assertOk();
            $this->assertNotEmpty($res->json('data.columns'), "Columns missing for {$key}");
            $this->assertNotEmpty($res->json('data.summary'), "Summary missing for {$key}");
            $this->assertNotEmpty($res->json('data.rows'), "Expected at least 1 row for {$key}");
        }

        // Spot-check key numeric invariants:
        // Pending Deliveries: 2 units pending @ 1,000 = 2,000
        $pending = $this->withHeaders($this->headers())
            ->getJson('/api/procurement/reports/pending-deliveries?product_id='.$this->product->id)
            ->assertOk();
        $this->assertEquals(2.0, (float) $pending->json('data.rows.0.pending_qty'));
        $this->assertEquals(2000.0, (float) $pending->json('data.rows.0.pending_value'));

        // PPV Analysis: 5 units * +50 = +250
        $ppv = $this->withHeaders($this->headers())
            ->getJson('/api/procurement/reports/purchase-price-variance?product_id='.$this->product->id)
            ->assertOk();
        $this->assertEquals(250.0, (float) $ppv->json('data.rows.0.variance'));

        // Formula-Safe CSV Export neutralizes leading '=' on supplier name & includes UTF-8 BOM
        $csvRes = $this->withHeaders($this->headers())
            ->get('/api/procurement/reports/supplier-spend-summary/csv')
            ->assertOk();
        $csv = $csvRes->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=SUM(A1:A2) Global Metals", $csv);
        $this->assertStringNotContainsString("\n=SUM(A1:A2)", $csv);

        // Unknown report key fails cleanly with 422
        $this->withHeaders($this->headers())
            ->getJson('/api/procurement/reports/non-existent-report')
            ->assertStatus(422);
    }
}
