<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Models\{Company, Customer, FinancialYear, Product, Supplier, Transaction, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingExecutiveSuiteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    private Customer $customer;

    private Supplier $supplier;

    private Product $product;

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

        $this->customer = Customer::create(['name' => 'Atlas Industries', 'phone' => '0300-1112223', 'is_active' => true]);
        $this->supplier = Supplier::create(['name' => 'Orient Steel Co', 'phone' => '0300-3334445', 'is_active' => true]);
        $this->product = Product::create([
            'sku' => 'ACC-TEST-01',
            'name' => 'Hydraulic Valve',
            'unit' => 'pcs',
            'purchase_price' => 500,
            'average_cost' => 500,
            'sale_price' => 900,
            'current_stock' => 20,
            'minimum_stock_level' => 5,
            'is_active' => true,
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

    public function test_finance_dashboard_statements_pdfs_csv_cash_flow_and_subledgers(): void
    {
        $date = $this->fy->start_date->toDateString();

        // 1. Generate realistic GL activity: Sale (5 units @ 900 = 4,500; PKR 2,000 received via bank; 2,500 open AR)
        $this->withHeaders($this->headers())->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'sale_date' => $date,
            'paid_amount' => 2000,
            'payment_method' => 'bank_transfer',
            'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 900]],
        ])->assertCreated();

        // 2. PO -> GRN (creates GRNI Clearing sub-ledger entry for Orient Steel Co)
        $poRes = $this->withHeaders($this->headers())->postJson('/api/purchase-orders', [
            'supplier_id' => $this->supplier->id,
            'order_date' => $date,
            'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 500]],
        ])->assertCreated();
        $poId = $poRes->json('data.id');
        $poItemId = $poRes->json('data.items.0.id');

        $this->withHeaders($this->headers())->postJson("/api/purchase-orders/{$poId}/approve")->assertOk();
        $this->withHeaders($this->headers())->postJson('/api/receiving-orders', [
            'purchase_order_id' => $poId,
            'received_date' => $date,
            'items' => [['purchase_order_item_id' => $poItemId, 'received_qty' => 4]],
        ])->assertCreated();

        // 3. Finance Executive Dashboard
        $dash = $this->withHeaders($this->headers())->getJson('/api/gl/dashboard')->assertOk();
        $this->assertTrue((bool) $dash->json('data.kpis.gl_healthy'));
        $this->assertTrue((bool) $dash->json('data.balance_sheet_summary.is_balanced'));
        $this->assertSame(200000, $dash->json('data.kpis.liquidity_minor'));
        $this->assertSame(250000, $dash->json('data.kpis.open_ar_minor'));
        $this->assertSame(200000, $dash->json('data.kpis.open_ap_grni_minor'));

        // 4. Direct Cash Flow Statement reconciles Opening + Net Change === Closing
        $cf = $this->withHeaders($this->headers())
            ->getJson("/api/gl/cash-flow?date_from={$date}&date_to={$date}")
            ->assertOk();
        $this->assertTrue((bool) $cf->json('data.summary.is_reconciled'));
        $this->assertSame(200000, $cf->json('data.summary.closing_cash_minor'));

        // 5. All 4 Statutory Statement PDFs & CSVs + Journal Voucher PDF
        foreach (['trial-balance', 'income-statement', 'balance-sheet', 'cash-flow'] as $type) {
            $qs = $type === 'balance-sheet' ? "as_of={$date}" : "date_from={$date}&date_to={$date}";
            $pdf = $this->withHeaders($this->headers())->get("/api/gl/statements/{$type}/pdf?{$qs}")->assertOk();
            $this->assertStringStartsWith('%PDF-', $pdf->getContent(), "PDF failed for {$type}");

            $csv = $this->withHeaders($this->headers())->get("/api/gl/statements/{$type}/csv?{$qs}")->assertOk();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv->getContent(), "CSV BOM missing for {$type}");
        }

        $tx = Transaction::latest('id')->firstOrFail();
        $jvPdf = $this->withHeaders($this->headers())->get("/api/gl/transactions/{$tx->id}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $jvPdf->getContent());

        // 6. All 5 Sub-Ledger Control Accounts reconcile 1:1 with zero delta
        foreach (['CUSTOMER', 'VENDOR', 'GRNI', 'EMPLOYEE_LOANS', 'NET_SALARY'] as $ctrl) {
            $sub = $this->withHeaders($this->headers())->getJson("/api/gl/subledgers/{$ctrl}")->assertOk();
            $this->assertTrue((bool) $sub->json('data.is_reconciled'), "Subledger {$ctrl} out of sync");
            $this->assertSame(0, $sub->json('data.delta_minor'));
        }

        // Drill-down statement for Customer AR
        $drill = $this->withHeaders($this->headers())
            ->getJson("/api/gl/subledgers/CUSTOMER/{$this->customer->id}")
            ->assertOk();
        $this->assertSame(250000, $drill->json('data.closing_balance_minor'));
        $this->assertNotEmpty($drill->json('data.entries'));
    }
}
