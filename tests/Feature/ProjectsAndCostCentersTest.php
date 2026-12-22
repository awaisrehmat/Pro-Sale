<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Models\{Company, Customer, FinancialYear, Project, Supplier, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, DatabaseSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectsAndCostCentersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->company = Company::firstOrFail();
        app(CompanyContext::class)->set($this->company);

        $this->fy = FinancialYear::where('company_id', $this->company->id)->where('status', 'active')->firstOrFail();
        app(FinancialYearContext::class)->set($this->fy);
        ChartOfAccountsSeeder::seedForActiveCompany();

        Sanctum::actingAs($this->admin);
    }

    private function headers(): array
    {
        return [
            'X-Company-Id' => (string) $this->company->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ];
    }

    public function test_project_milestones_billing_cost_allocation_reversal_pnl_pdf_and_gl_health(): void
    {
        $date = $this->fy->start_date->toDateString();
        $customer = Customer::create(['name' => 'Apex Logistics Group', 'phone' => '0300-1122334', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'Premier Steel Works', 'phone' => '0300-6677889', 'is_active' => true]);

        // 1. Create Billable Client Project
        $prjRes = $this->withHeaders($this->headers())->postJson('/api/gl/projects', [
            'name' => 'Cold Storage Facility Buildout',
            'project_type' => 'CLIENT_CONTRACT',
            'customer_id' => $customer->id,
            'start_date' => $date,
            'target_end_date' => $this->fy->end_date->toDateString(),
            'contract_value' => 2500000,
            'budget_cost' => 1800000,
            'status' => 'ACTIVE',
        ])->assertCreated();
        $prjId = $prjRes->json('data.id');

        // 2. Add 2 Weighted Milestones (40% + 60%)
        $ms1 = $this->withHeaders($this->headers())->postJson("/api/gl/projects/{$prjId}/milestones", [
            'title' => 'Phase 1 · Civil Foundation & Steel Structure',
            'due_date' => $date,
            'weight_percent' => 40,
            'billing_amount' => 1000000,
        ])->assertCreated()->json('data.id');

        $this->withHeaders($this->headers())->postJson("/api/gl/projects/{$prjId}/milestones", [
            'title' => 'Phase 2 · Refrigeration Commissioning & Handover',
            'due_date' => $this->fy->end_date->toDateString(),
            'weight_percent' => 60,
            'billing_amount' => 1500000,
        ])->assertCreated();

        // 3. Bill Milestone 1 via AR Control -> progress becomes 40%, actual_revenue = 1,000,000
        $billRes = $this->withHeaders($this->headers())->postJson("/api/gl/projects/milestones/{$ms1}/bill", [
            'billing_date' => $date,
            'payment_method' => 'ar_invoice',
            'reference_no' => 'INV-PRJ-01',
        ])->assertCreated();
        $this->assertNotNull($billRes->json('data.gl_transaction_id'));

        $project = Project::findOrFail($prjId);
        $this->assertSame(40, $project->progress_percent);
        $this->assertSame(100_000_000, $project->actual_revenue_minor);

        // 4. Post Material Cost via Bank (450,000) + Subcontractor Cost via AP Credit (150,000)
        $this->withHeaders($this->headers())->postJson("/api/gl/projects/{$prjId}/entries", [
            'entry_type' => 'COST',
            'category' => 'MATERIAL',
            'entry_date' => $date,
            'description' => 'Insulated cold-room panels batch #1',
            'amount' => 450000,
            'payment_method' => 'bank_transfer',
        ])->assertCreated();

        $subEntryId = $this->withHeaders($this->headers())->postJson("/api/gl/projects/{$prjId}/entries", [
            'entry_type' => 'COST',
            'category' => 'SUBCONTRACTOR',
            'entry_date' => $date,
            'description' => 'Duplicate civil crew invoice',
            'amount' => 150000,
            'payment_method' => 'ap_credit',
            'supplier_id' => $supplier->id,
        ])->assertCreated()->json('data.id');

        $this->assertSame(60_000_000, $project->fresh()->actual_cost_minor);

        // 5. Reverse the duplicate AP cost entry -> restores actual_cost to 450,000
        $this->withHeaders($this->headers())->postJson("/api/gl/projects/entries/{$subEntryId}/reverse", [
            'reason' => 'Duplicate billing removed',
        ])->assertOk();

        $project->refresh();
        $this->assertSame(45_000_000, $project->actual_cost_minor);

        // 6. Overview KPIs + Project Profitability P&L Statement PDF
        $ov = $this->withHeaders($this->headers())->getJson('/api/gl/projects/overview')->assertOk();
        $this->assertSame(55_000_000, $ov->json('data.summary.net_profit_minor')); // 1,000,000 - 450,000 = 550,000
        $this->assertEquals(55.0, $ov->json('data.summary.overall_margin_percent'));

        $pdf = $this->withHeaders($this->headers())->get("/api/gl/projects/{$prjId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        // 7. Immutable GL MUST remain 100% HEALTHY with 0 zero-sum delta & intact SHA-256 hash chain!
        $report = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($report['healthy']);
        $this->assertEquals(0, $report['zero_sum']['delta_minor']);
        $this->assertTrue($report['hash_chain']['is_valid']);
    }
}
