<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\{ChartOfAccountsService, LedgerReconciliationService};
use App\Models\{Company, Customer, FinancialYear, Product, Sale, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesReturnsCreditNotesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    private Customer $customer;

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

        $this->customer = Customer::create([
            'name' => 'Beacon Electronics',
            'phone' => '0300-8889990',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'sku' => 'SRN-LED-01',
            'name' => 'LED Floodlight 100W',
            'unit' => 'pcs',
            'purchase_price' => 400,
            'average_cost' => 400,
            'sale_price' => 600,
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

    public function test_sales_return_ar_credit_note_cash_refund_reversal_and_pdf(): void
    {
        $date = $this->fy->start_date->toDateString();

        // 1. Create an unpaid Sale of 10 units @ PKR 600 (subtotal 6,000, header discount 200, tax 600 => total 6,400)
        $saleRes = $this->withHeaders($this->headers())->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'sale_date' => $date,
            'discount' => 200,
            'tax' => 600,
            'paid_amount' => 0,
            'payment_method' => 'bank_transfer',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 600, 'discount' => 0],
            ],
        ])->assertCreated();

        $saleId = $saleRes->json('data.id');
        $saleItemId = $saleRes->json('data.items.0.id');
        $this->assertEquals(10.0, (float) $this->product->fresh()->current_stock);

        // Cash refund must be blocked when invoice paid_amount === 0
        $this->withHeaders($this->headers())->postJson('/api/sales-workflow/returns', [
            'sale_id' => $saleId,
            'return_date' => $date,
            'refund_mode' => 'CASH_REFUND',
            'reason' => 'Attempted refund on unpaid invoice',
            'items' => [['sale_item_id' => $saleItemId, 'returned_qty' => 2, 'restock' => true]],
        ])->assertStatus(422);

        // 2. Post AR Credit Note for 5 of 10 units (50% share => sub 3,000, disc 100, tax 300 => credit 3,200; COGS 2,000)
        $retRes = $this->withHeaders($this->headers())->postJson('/api/sales-workflow/returns', [
            'sale_id' => $saleId,
            'return_date' => $date,
            'refund_mode' => 'AR_CREDIT',
            'reason' => '5 lights returned unopened',
            'items' => [['sale_item_id' => $saleItemId, 'returned_qty' => 5, 'restock' => true]],
        ])->assertCreated();

        $returnId = $retRes->json('data.id');
        $this->assertSame(300000, $retRes->json('data.subtotal_minor'));
        $this->assertSame(10000, $retRes->json('data.discount_minor'));
        $this->assertSame(30000, $retRes->json('data.tax_minor'));
        $this->assertSame(320000, $retRes->json('data.total_credit_minor'));
        $this->assertSame(200000, $retRes->json('data.total_cogs_minor'));

        // Stock restored +5 (10 -> 15), Sale due reduced (6,400 -> 3,200)
        $this->assertEquals(15.0, (float) $this->product->fresh()->current_stock);
        $saleFresh = Sale::findOrFail($saleId);
        $this->assertEquals(3200.0, (float) $saleFresh->returned_amount);
        $this->assertEquals(3200.0, (float) $saleFresh->due_amount);

        // Cannot cancel sale while an active return exists
        $this->withHeaders($this->headers())->postJson("/api/sales/{$saleId}/cancel")->assertStatus(422);

        // Customer Credit Note PDF
        $pdfRes = $this->withHeaders($this->headers())->get("/api/sales-workflow/returns/{$returnId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // GL Reconciliation healthy
        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy'], 'GL reconciliation after Sales Return failed: '.json_encode($recon));

        // 3. Reverse the Sales Return -> stock back to 10, due_amount restored to 6,400, GL reconciled
        $this->withHeaders($this->headers())->postJson("/api/sales-workflow/returns/{$returnId}/reverse", [
            'reason' => 'Customer retained items after replacement test',
        ])->assertOk();

        $this->assertEquals(10.0, (float) $this->product->fresh()->current_stock);
        $this->assertEquals(6400.0, (float) Sale::findOrFail($saleId)->due_amount);
        $this->assertTrue(app(LedgerReconciliationService::class)->reconcileActiveCompany()['healthy']);

        // 4. Paid Cash Sale + Direct Cash Refund (damaged item, restock=false)
        $cashSale = $this->withHeaders($this->headers())->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'sale_date' => $date,
            'paid_amount' => 1200,
            'payment_method' => 'cash',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 600]],
        ])->assertCreated();
        $cashSaleId = $cashSale->json('data.id');
        $cashSaleItemId = $cashSale->json('data.items.0.id');
        $this->assertEquals(8.0, (float) $this->product->fresh()->current_stock);

        $cashRef = $this->withHeaders($this->headers())->postJson('/api/sales-workflow/returns', [
            'sale_id' => $cashSaleId,
            'return_date' => $date,
            'refund_mode' => 'CASH_REFUND',
            'reason' => 'Broken glass lens - non-restockable',
            'items' => [['sale_item_id' => $cashSaleItemId, 'returned_qty' => 1, 'restock' => false]],
        ])->assertCreated();

        $this->assertSame(60000, $cashRef->json('data.total_credit_minor'));
        $this->assertSame(0, $cashRef->json('data.total_cogs_minor'));
        $this->assertEquals(8.0, (float) $this->product->fresh()->current_stock); // Not restocked!

        $this->withHeaders($this->headers())->getJson('/api/sales-workflow/returns')
            ->assertOk()
            ->assertJsonPath('data.kpis.posted_count', 1);
        $this->withHeaders($this->headers())->getJson('/api/sales-workflow/returns/sources')->assertOk();

        $this->assertTrue(app(LedgerReconciliationService::class)->reconcileActiveCompany()['healthy']);
    }
}
