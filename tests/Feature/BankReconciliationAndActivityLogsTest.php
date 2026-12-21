<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\Services\{ChartOfAccountsService, LedgerReconciliationService};
use App\Models\{ChartOfAccount, Company, Customer, FinancialYear, Product, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BankReconciliationAndActivityLogsTest extends TestCase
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

        $this->customer = Customer::create(['name' => 'Meridian Corp', 'phone' => '0300-1231234', 'is_active' => true]);
        $this->product = Product::create([
            'sku' => 'BR-ITEM-01',
            'name' => 'UPS Battery 12V',
            'unit' => 'pcs',
            'purchase_price' => 600,
            'average_cost' => 600,
            'sale_price' => 1000,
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

    public function test_bank_reconciliation_lifecycle_pdf_and_unified_activity_audit_logs(): void
    {
        $date = $this->fy->start_date->toDateString();

        // 1. Create two bank-paid sales: PKR 5,000 and PKR 3,000 => BANK_MAIN book balance = PKR 8,000
        $this->withHeaders($this->headers())->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'sale_date' => $date,
            'paid_amount' => 5000,
            'payment_method' => 'bank_transfer',
            'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 1000]],
        ])->assertCreated();

        $this->withHeaders($this->headers())->postJson('/api/sales', [
            'customer_id' => $this->customer->id,
            'sale_date' => $date,
            'paid_amount' => 3000,
            'payment_method' => 'bank_transfer',
            'items' => [['product_id' => $this->product->id, 'quantity' => 3, 'unit_price' => 1000]],
        ])->assertCreated();

        $bankAccount = ChartOfAccount::where('system_tag', SystemAccountTag::BANK_MAIN->value)->firstOrFail();

        // 2. Accounts endpoint & Workspace endpoint
        $this->withHeaders($this->headers())->getJson('/api/gl/bank-reconciliations/accounts')->assertOk();

        $ws = $this->withHeaders($this->headers())
            ->getJson("/api/gl/bank-reconciliations/workspace?account_id={$bankAccount->id}&statement_date={$date}")
            ->assertOk();

        $this->assertSame(800000, $ws->json('data.book_balance_minor'));
        $entries = $ws->json('data.unreconciled_entries');
        $this->assertCount(2, $entries);

        $firstEntryId = $entries[0]['ledger_entry_id']; // PKR 5,000 deposit

        // 3. Save draft with mismatched closing balance (6,000 vs cleared 5,000) -> finalize must fail 422
        $draftRes = $this->withHeaders($this->headers())->postJson('/api/gl/bank-reconciliations/draft', [
            'account_id' => $bankAccount->id,
            'statement_date' => $date,
            'statement_closing' => 6000,
            'cleared_entry_ids' => [$firstEntryId],
        ])->assertOk();
        $draftId = $draftRes->json('data.id');
        $this->assertSame(100000, $draftRes->json('data.difference_minor'));

        $this->withHeaders($this->headers())->postJson("/api/gl/bank-reconciliations/{$draftId}/finalize")->assertStatus(422);

        // 4. Correct closing balance to 5,000 (PKR 3,000 remains deposit in transit) -> difference === 0 -> finalize OK!
        $draftOk = $this->withHeaders($this->headers())->postJson('/api/gl/bank-reconciliations/draft', [
            'account_id' => $bankAccount->id,
            'statement_date' => $date,
            'statement_closing' => 5000,
            'notes' => 'Matched bank statement',
            'cleared_entry_ids' => [$firstEntryId],
        ])->assertOk();
        $this->assertSame(0, $draftOk->json('data.difference_minor'));
        $this->assertSame(300000, $draftOk->json('data.unreconciled_deposits_minor'));

        $finRes = $this->withHeaders($this->headers())->postJson("/api/gl/bank-reconciliations/{$draftId}/finalize")->assertOk();
        $this->assertSame('FINALIZED', $finRes->json('data.status'));

        // Official Bank Reconciliation Statement PDF
        $pdfRes = $this->withHeaders($this->headers())->get("/api/gl/bank-reconciliations/{$draftId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // Reloading workspace now shows only 1 remaining unreconciled entry (3,000) & prior cleared = 5,000
        $wsAfter = $this->withHeaders($this->headers())
            ->getJson("/api/gl/bank-reconciliations/workspace?account_id={$bankAccount->id}&statement_date={$date}")
            ->assertOk();
        $this->assertSame(500000, $wsAfter->json('data.prior_cleared_balance_minor'));
        $this->assertCount(1, $wsAfter->json('data.unreconciled_entries'));

        // 5. Unified Enterprise Activity & Audit Logs + CSV Export
        $logsRes = $this->withHeaders($this->headers())->getJson('/api/activity-logs')->assertOk();
        $events = collect($logsRes->json('data.events'));
        $this->assertTrue($events->contains(fn ($e) => $e['action'] === 'BANK_RECONCILIATION_FINALIZED'));
        $this->assertGreaterThanOrEqual(3, $logsRes->json('data.summary.total_events'));

        $csvRes = $this->withHeaders($this->headers())->get('/api/activity-logs/csv')->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvRes->getContent());
        $this->assertStringContainsString('BANK_RECONCILIATION_FINALIZED', $csvRes->getContent());

        // Immutable GL remains 100% healthy
        $this->assertTrue(app(LedgerReconciliationService::class)->reconcileActiveCompany()['healthy']);
    }
}
