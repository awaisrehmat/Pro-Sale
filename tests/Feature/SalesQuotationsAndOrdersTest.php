<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\{ChartOfAccountsService, LedgerReconciliationService};
use App\Models\{
    Company,
    Customer,
    Employee,
    FinancialYear,
    HrDepartment,
    Product,
    SalesOrder,
    SalesQuotation,
    User,
};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesQuotationsAndOrdersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    private Customer $customer;

    private Product $product;

    private Employee $rep;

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

        $this->customer = Customer::create([
            'name' => 'Skyline Builders Ltd',
            'phone' => '0321-4445556',
            'email' => 'procurement@skyline.test',
            'address' => 'Plot 42, Industrial Estate, Lahore',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'sku' => 'SLS-PNL-01',
            'name' => 'Solar Inverter 5kW',
            'unit' => 'pcs',
            'purchase_price' => 1000,
            'average_cost' => 1000,
            'sale_price' => 1500,
            'current_stock' => 25,
            'minimum_stock_level' => 5,
            'is_active' => true,
        ]);

        $dept = HrDepartment::firstOrCreate(['code' => 'OPS'], ['name' => 'Operations', 'is_active' => true]);
        $this->rep = Employee::create([
            'employee_code' => 'EMP-SLS-01',
            'name' => 'Hamza Raza',
            'department_id' => $dept->id,
            'designation' => 'Account Executive',
            'joining_date' => '2026-01-01',
            'base_salary_minor' => 9500000,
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

    public function test_quotation_to_sales_order_partial_invoicing_pdfs_and_dashboard(): void
    {
        $date = $this->fy->start_date->toDateString();

        // 1. Create Sales Quotation (10 units @ PKR 1,500 = 15,000; tax 1,000; total = 16,000)
        $qRes = $this->withHeaders($this->headers())->postJson('/api/sales-workflow/quotations', [
            'customer_id' => $this->customer->id,
            'salesperson_employee_id' => $this->rep->id,
            'quotation_date' => $date,
            'valid_until' => $date,
            'payment_terms' => 'Net 15',
            'tax' => 1000,
            'send_now' => false,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 1500, 'discount' => 0],
            ],
        ])->assertCreated();

        $quoteId = $qRes->json('data.id');
        $this->assertSame('DRAFT', $qRes->json('data.status'));
        $this->assertSame(1600000, $qRes->json('data.grand_total_minor'));

        // Transition DRAFT -> SENT -> ACCEPTED
        $this->withHeaders($this->headers())->postJson("/api/sales-workflow/quotations/{$quoteId}/transition", ['action' => 'send'])->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/sales-workflow/quotations/{$quoteId}/transition", ['action' => 'accept'])->assertOk();

        // Official Quotation PDF
        $qPdf = $this->withHeaders($this->headers())->get("/api/sales-workflow/quotations/{$quoteId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $qPdf->getContent());

        // 2. Convert Quotation -> Sales Order (auto-confirmed)
        $soRes = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/quotations/{$quoteId}/convert-order", [
            'order_date' => $date,
            'auto_confirm' => true,
        ])->assertCreated();

        $soId = $soRes->json('data.id');
        $soItemId = $soRes->json('data.items.0.id');
        $this->assertSame('CONFIRMED', $soRes->json('data.status'));
        $this->assertSame('CONVERTED', SalesQuotation::findOrFail($quoteId)->status);

        // Sales Order PDF & Delivery Challan PDF
        $soPdf = $this->withHeaders($this->headers())->get("/api/sales-workflow/orders/{$soId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $soPdf->getContent());
        $dcPdf = $this->withHeaders($this->headers())->get("/api/sales-workflow/orders/{$soId}/delivery-challan/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $dcPdf->getContent());

        // 3. Partial Invoice 4 of 10 units with PKR 2,000 upfront receipt
        $inv1 = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/orders/{$soId}/invoice", [
            'sale_date' => $date,
            'paid_amount' => 2000,
            'payment_method' => 'bank_transfer',
            'items' => [['sales_order_item_id' => $soItemId, 'invoice_qty' => 4]],
        ])->assertCreated();

        $this->assertSame('PARTIALLY_INVOICED', SalesOrder::findOrFail($soId)->status);
        $this->assertEquals(21.0, (float) $this->product->fresh()->current_stock);
        $this->assertSame($soId, $inv1->json('data.sales_order_id'));

        // Cannot over-invoice (7 > remaining 6)
        $this->withHeaders($this->headers())->postJson("/api/sales-workflow/orders/{$soId}/invoice", [
            'sale_date' => $date,
            'items' => [['sales_order_item_id' => $soItemId, 'invoice_qty' => 7]],
        ])->assertStatus(422);

        // 4. Final Invoice for remaining 6 units
        $this->withHeaders($this->headers())->postJson("/api/sales-workflow/orders/{$soId}/invoice", [
            'sale_date' => $date,
            'items' => [['sales_order_item_id' => $soItemId, 'invoice_qty' => 6]],
        ])->assertCreated();

        $this->assertSame('INVOICED', SalesOrder::findOrFail($soId)->status);
        $this->assertEquals(15.0, (float) $this->product->fresh()->current_stock);

        // 5. Direct Quotation -> Sales Invoice conversion (2 units)
        $q2Res = $this->withHeaders($this->headers())->postJson('/api/sales-workflow/quotations', [
            'customer_id' => $this->customer->id,
            'quotation_date' => $date,
            'send_now' => true,
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 1500]],
        ])->assertCreated();
        $q2Id = $q2Res->json('data.id');

        $directInv = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/quotations/{$q2Id}/convert-invoice", [
            'sale_date' => $date,
            'paid_amount' => 3000,
            'payment_method' => 'cash',
        ])->assertCreated();
        $this->assertSame('CONVERTED', SalesQuotation::findOrFail($q2Id)->status);
        $this->assertSame($q2Id, $directInv->json('data.sales_quotation_id'));
        $this->assertEquals(13.0, (float) $this->product->fresh()->current_stock);

        // 6. Sales Dashboard & GL Reconciliation
        $dash = $this->withHeaders($this->headers())->getJson('/api/sales-workflow/dashboard')->assertOk();
        $this->assertGreaterThanOrEqual(1900000, $dash->json('data.kpis.total_revenue_minor'));
        $this->assertGreaterThanOrEqual(500000, $dash->json('data.kpis.collections_minor'));
        $this->assertCount(5, $dash->json('data.pipeline'));

        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy'], 'GL reconciliation after Sales O2C failed: '.json_encode($recon));
    }
}
