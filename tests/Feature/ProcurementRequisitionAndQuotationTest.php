<?php

namespace Tests\Feature;

use App\Models\{
    Company,
    FinancialYear,
    Group,
    Product,
    PurchaseOrder,
    PurchaseRequisition,
    Supplier,
    User,
    VendorQuotation,
};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, HrFoundationSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProcurementRequisitionAndQuotationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['procurement.manage', 'hr.view', 'products.view', 'suppliers.view'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Proc Test Group', 'code' => 'PTG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Supply Chain Corp', 'code' => 'SCC']);
        $this->admin = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->assignRole($adminRole);
        $this->admin->companies()->attach($this->company);

        app(CompanyContext::class)->set($this->company);

        $fy = FinancialYear::create([
            'company_id' => $this->company->id,
            'name' => '2026-2027',
            'start_date' => '2026-01-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
        app(FinancialYearContext::class)->set($fy);

        ChartOfAccountsSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany();
        HrFoundationSeeder::seedForActiveCompany();

        Sanctum::actingAs($this->admin);
    }

    public function test_requisition_approval_merge_l1_comparative_statement_award_to_po_and_pdfs(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];

        $p1 = Product::create([
            'sku' => 'BOX-100',
            'name' => 'Heavy Duty Carton Box',
            'unit' => 'pc',
            'purchase_price' => 120,
            'sale_price' => 180,
            'current_stock' => 5,
            'minimum_stock_level' => 20, // Triggers Low-Stock Reorder Watchlist on Dashboard!
            'is_active' => true,
        ]);
        $p2 = Product::create([
            'sku' => 'TAPE-200',
            'name' => 'Industrial Packing Tape',
            'unit' => 'roll',
            'purchase_price' => 85,
            'sale_price' => 130,
            'current_stock' => 50,
            'minimum_stock_level' => 10,
            'is_active' => true,
        ]);

        $supA = Supplier::create(['name' => 'Alpha Packaging Co', 'is_active' => true]);
        $supB = Supplier::create(['name' => 'Beta Industrial Supplies', 'is_active' => true]);

        // 1. Create 2 Requisitions (PR1 & PR2), approve both, and test Merging into 1 consolidated PR
        $pr1Res = $this->withHeaders($headers)
            ->postJson('/api/procurement/requisitions', [
                'requisition_type' => 'GOODS',
                'requisition_date' => '2026-12-10',
                'priority' => 'URGENT',
                'justification' => 'Warehouse carton replenishment',
                'submit_now' => true,
                'items' => [
                    ['product_id' => $p1->id, 'requested_qty' => 100, 'estimated_unit_price' => 120],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'SUBMITTED');

        $pr2Res = $this->withHeaders($headers)
            ->postJson('/api/procurement/requisitions', [
                'requisition_type' => 'GOODS',
                'requisition_date' => '2026-12-11',
                'priority' => 'NORMAL',
                'submit_now' => false,
                'items' => [
                    ['product_id' => $p1->id, 'requested_qty' => 50, 'estimated_unit_price' => 120],
                    ['product_id' => $p2->id, 'requested_qty' => 40, 'estimated_unit_price' => 85],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT');

        $pr1Id = $pr1Res->json('data.id');
        $pr2Id = $pr2Res->json('data.id');

        // HOD -> Procurement Approve PR1; Direct Approve PR2
        $this->withHeaders($headers)->postJson("/api/procurement/requisitions/{$pr1Id}/transition", ['action' => 'hod_approve'])->assertOk()->assertJsonPath('data.status', 'HOD_APPROVED');
        $this->withHeaders($headers)->postJson("/api/procurement/requisitions/{$pr1Id}/transition", ['action' => 'approve'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->withHeaders($headers)->postJson("/api/procurement/requisitions/{$pr2Id}/transition", ['action' => 'approve'])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        // Merge PR1 + PR2 -> consolidates BOX-100 to 150 pcs + TAPE-200 40 rolls!
        $mergeRes = $this->withHeaders($headers)
            ->postJson('/api/procurement/requisitions/merge', [
                'requisition_ids' => [$pr1Id, $pr2Id],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonCount(2, 'data.items');

        $mergedPrId = $mergeRes->json('data.id');
        $mergedItems = collect($mergeRes->json('data.items'))->keyBy('product_id');
        $this->assertEquals(150.0, (float) $mergedItems[$p1->id]['requested_qty']);
        $this->assertEquals(40.0, (float) $mergedItems[$p2->id]['requested_qty']);
        $this->assertSame('MERGED', PurchaseRequisition::findOrFail($pr1Id)->status);

        // PR PDF renders valid PDF binary
        $prPdf = $this->withHeaders($headers)->get("/api/procurement/requisitions/{$mergedPrId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $prPdf->getContent());

        // 2. Record 2 competing Vendor Quotations (Alpha higher, Beta lower -> Beta flagged L1!)
        $qA = $this->withHeaders($headers)
            ->postJson('/api/procurement/quotations', [
                'purchase_requisition_id' => $mergedPrId,
                'supplier_id' => $supA->id,
                'quotation_date' => '2026-12-15',
                'delivery_days' => 5,
                'payment_terms' => 'Net 30',
                'items' => [
                    ['purchase_requisition_item_id' => $mergedItems[$p1->id]['id'], 'product_id' => $p1->id, 'item_description' => $p1->name, 'quantity' => 150, 'unit_price' => 125],
                    ['purchase_requisition_item_id' => $mergedItems[$p2->id]['id'], 'product_id' => $p2->id, 'item_description' => $p2->name, 'quantity' => 40, 'unit_price' => 90],
                ],
            ])
            ->assertCreated();

        $qB = $this->withHeaders($headers)
            ->postJson('/api/procurement/quotations', [
                'purchase_requisition_id' => $mergedPrId,
                'supplier_id' => $supB->id,
                'quotation_date' => '2026-12-15',
                'delivery_days' => 7,
                'payment_terms' => 'Net 45',
                'items' => [
                    ['purchase_requisition_item_id' => $mergedItems[$p1->id]['id'], 'product_id' => $p1->id, 'item_description' => $p1->name, 'quantity' => 150, 'unit_price' => 112],
                    ['purchase_requisition_item_id' => $mergedItems[$p2->id]['id'], 'product_id' => $p2->id, 'item_description' => $p2->name, 'quantity' => 40, 'unit_price' => 80],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_lowest_bid', true);

        $qAId = $qA->json('data.id');
        $qBId = $qB->json('data.id');
        $this->assertFalse((bool) VendorQuotation::findOrFail($qAId)->is_lowest_bid);

        // 3. Comparative Matrix & Comparative Statement PDF
        $compRes = $this->withHeaders($headers)
            ->getJson("/api/procurement/requisitions/{$mergedPrId}/comparative")
            ->assertOk()
            ->assertJsonCount(2, 'data.quotations')
            ->assertJsonCount(2, 'data.matrix_rows');

        $this->assertTrue((bool) $compRes->json("data.matrix_rows.0.quotes.{$qBId}.is_lowest_line"));

        $compPdf = $this->withHeaders($headers)->get("/api/procurement/requisitions/{$mergedPrId}/comparative/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $compPdf->getContent());

        // 4. Award Winning L1 Quote (Beta) -> auto-creates & approves Purchase Order + rejects competing quote + converts PR!
        $awardRes = $this->withHeaders($headers)
            ->postJson("/api/procurement/quotations/{$qBId}/award", [
                'create_po' => true,
                'auto_approve_po' => true,
                'order_date' => '2026-12-16',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'AWARDED')
            ->assertJsonPath('data.awarded_purchase_order.status', 'APPROVED');

        $poId = $awardRes->json('data.awarded_purchase_order_id');
        $this->assertNotNull($poId);
        $po = PurchaseOrder::findOrFail($poId);
        $this->assertSame($mergedPrId, $po->purchase_requisition_id);
        $this->assertSame($qBId, $po->vendor_quotation_id);
        $this->assertSame('REJECTED', VendorQuotation::findOrFail($qAId)->status);
        $this->assertSame('CONVERTED', PurchaseRequisition::findOrFail($mergedPrId)->status);

        // 5. Procurement Executive Dashboard reflects open PO & Low-Stock Reorder Alert
        $dashRes = $this->withHeaders($headers)
            ->getJson('/api/procurement/dashboard')
            ->assertOk();
        $this->assertGreaterThanOrEqual(1, $dashRes->json('data.kpis.open_pos_count'));
        $this->assertGreaterThanOrEqual(1, $dashRes->json('data.kpis.low_stock_count'));

        // 6. Official FPDF PO, GRN & 3-Way Vendor Invoice PDFs + Direct PR-to-PO conversion
        $poPdf = $this->withHeaders($headers)->get("/api/purchase-orders/{$poId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $poPdf->getContent());

        $poItems = $po->items()->get();
        $grnRes = $this->withHeaders($headers)->postJson('/api/receiving-orders', [
            'purchase_order_id' => $poId,
            'received_date' => '2026-12-17',
            'items' => $poItems->map(fn ($i) => ['purchase_order_item_id' => $i->id, 'received_qty' => $i->ordered_qty])->all(),
        ])->assertCreated();
        $grnId = $grnRes->json('data.id');

        $grnPdf = $this->withHeaders($headers)->get("/api/receiving-orders/{$grnId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $grnPdf->getContent());

        $grnItems = collect($grnRes->json('data.items'));
        $invRes = $this->withHeaders($headers)->postJson('/api/vendor-invoices', [
            'receiving_order_id' => $grnId,
            'supplier_invoice_number' => 'BETA-INV-501',
            'invoice_date' => '2026-12-18',
            'items' => $grnItems->map(fn ($i) => [
                'receiving_order_item_id' => $i['id'],
                'invoiced_qty' => $i['received_qty'],
                'invoice_unit_price' => round(($i['po_unit_cost_minor'] / 100) + 2, 2), // Deliberate +2 PPV!
            ])->all(),
        ])->assertCreated();
        $invId = $invRes->json('data.id');

        $invPdf = $this->withHeaders($headers)->get("/api/vendor-invoices/{$invId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $invPdf->getContent());
    }
}
