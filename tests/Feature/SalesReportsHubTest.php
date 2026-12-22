<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Models\{
    Company,
    Customer,
    Employee,
    FinancialYear,
    HrDepartment,
    Product,
    User,
};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesReportsHubTest extends TestCase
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

        // Formula-injection prefix to verify CSV neutralization
        $this->customer = Customer::create([
            'name' => '=HYPERLINK("http://evil") Prime Retail',
            'phone' => '0300-6667777',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'sku' => 'SRPT-01',
            'name' => 'Smart Energy Meter',
            'unit' => 'pcs',
            'purchase_price' => 800,
            'average_cost' => 800,
            'sale_price' => 1200,
            'current_stock' => 30,
            'minimum_stock_level' => 5,
            'is_active' => true,
        ]);

        $dept = HrDepartment::firstOrCreate(['code' => 'OPS'], ['name' => 'Operations', 'is_active' => true]);
        $this->rep = Employee::create([
            'employee_code' => 'EMP-SRPT-01',
            'name' => 'Zainab Malik',
            'department_id' => $dept->id,
            'designation' => 'Sales Lead',
            'joining_date' => '2026-01-01',
            'base_salary_minor' => 10000000,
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

    public function test_all_10_sales_reports_and_formula_safe_csv_export(): void
    {
        $date = $this->fy->start_date->toDateString();

        // 1. Sales Quotation -> Convert to Sales Order (10 units @ 1,200 + tax 1,200)
        $qRes = $this->withHeaders($this->headers())->postJson('/api/sales-workflow/quotations', [
            'customer_id' => $this->customer->id,
            'salesperson_employee_id' => $this->rep->id,
            'quotation_date' => $date,
            'tax' => 1200,
            'send_now' => true,
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 1200]],
        ])->assertCreated();
        $quoteId = $qRes->json('data.id');

        $soRes = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/quotations/{$quoteId}/convert-order", [
            'order_date' => $date,
            'auto_confirm' => true,
        ])->assertCreated();
        $soId = $soRes->json('data.id');
        $soItemId = $soRes->json('data.items.0.id');

        // 2. Partial Invoice 6 of 10 units (leaves 4 pending dispatch!) with PKR 3,000 upfront receipt
        $invRes = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/orders/{$soId}/invoice", [
            'sale_date' => $date,
            'paid_amount' => 3000,
            'payment_method' => 'bank_transfer',
            'items' => [['sales_order_item_id' => $soItemId, 'invoice_qty' => 6]],
        ])->assertCreated();
        $saleId = $invRes->json('data.id');
        $saleItemId = $invRes->json('data.items.0.id');

        // 3. Sales Return for 1 unit (AR Credit Note)
        $this->withHeaders($this->headers())->postJson('/api/sales-workflow/returns', [
            'sale_id' => $saleId,
            'return_date' => $date,
            'refund_mode' => 'AR_CREDIT',
            'reason' => '1 surplus meter returned',
            'items' => [['sale_item_id' => $saleItemId, 'returned_qty' => 1, 'restock' => true]],
        ])->assertCreated();

        // Verify meta catalog has 10 reports
        $metaRes = $this->withHeaders($this->headers())->getJson('/api/sales-workflow/reports/meta')->assertOk();
        $catalog = $metaRes->json('data.catalog');
        $this->assertCount(10, $catalog);

        // Execute all 10 reports and verify non-empty columns, summary & rows
        foreach ($catalog as $entry) {
            $key = $entry['key'];
            $res = $this->withHeaders($this->headers())->getJson("/api/sales-workflow/reports/{$key}")->assertOk();
            $this->assertNotEmpty($res->json('data.columns'), "Missing columns for {$key}");
            $this->assertNotEmpty($res->json('data.summary'), "Missing summary for {$key}");
            $this->assertNotEmpty($res->json('data.rows'), "Expected rows for {$key}");
        }

        // Spot-check Pending Sales Orders: 4 units pending @ 1,200 = 4,800
        $pending = $this->withHeaders($this->headers())
            ->getJson('/api/sales-workflow/reports/pending-sales-orders?product_id='.$this->product->id)
            ->assertOk();
        $this->assertEquals(4.0, (float) $pending->json('data.rows.0.pending_qty'));
        $this->assertEquals(4800.0, (float) $pending->json('data.rows.0.pending_value'));

        // Formula-safe CSV export neutralizes leading '=' on customer name & includes UTF-8 BOM
        $csvRes = $this->withHeaders($this->headers())
            ->get('/api/sales-workflow/reports/customer-scorecard/csv')
            ->assertOk();
        $csv = $csvRes->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);

        // Unknown report key fails cleanly with 422
        $this->withHeaders($this->headers())
            ->getJson('/api/sales-workflow/reports/unknown-report-key')
            ->assertStatus(422);
    }
}
