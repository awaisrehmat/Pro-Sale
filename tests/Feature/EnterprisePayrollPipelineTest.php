<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Domain\Payroll\Services\{EmployeeLoanService, TaxCalculatorService};
use App\Models\{Company, Employee, FinancialYear, Group, HrAttendanceRecord, HrPayrollAdjustment, PayrollItem, PayrollRun, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, HrFoundationSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EnterprisePayrollPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.settings', 'hr.attendance', 'payroll.manage', 'hr.ess'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Payroll Group', 'code' => 'PG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Payroll Corp', 'code' => 'PAYCO']);
        $this->admin = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->companies()->attach($this->company);
        $this->admin->assignRole($adminRole);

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
        HrFoundationSeeder::seedForActiveCompany();

        Sanctum::actingAs($this->admin);
    }

    public function test_progressive_fbr_tax_slabs_calculate_accurately(): void
    {
        $calc = app(TaxCalculatorService::class);

        $low = new Employee(['tax_exempt' => false]);
        // 50,000/mo = 600,000/yr -> 0% bracket
        $this->assertEquals(0, $calc->calculateMonthlyTaxMinor($low, 50_000_00));

        // 100,000/mo = 1,200,000/yr -> 5% on excess over 600,000 = 30,000/yr = 2,500/mo
        $this->assertEquals(2_500_00, $calc->calculateMonthlyTaxMinor($low, 100_000_00));

        // Tax exempt employee pays 0 regardless of salary
        $exempt = new Employee(['tax_exempt' => true]);
        $this->assertEquals(0, $calc->calculateMonthlyTaxMinor($exempt, 500_000_00));
    }

    public function test_full_five_stage_payroll_pipeline_with_hold_release_payslip_csv_and_balanced_gl(): void
    {
        $emp1 = Employee::create([
            'employee_code' => 'EMP-P1',
            'name' => 'Ayesha Khan',
            'cnic' => '35202-1111111-2',
            'base_salary_minor' => 150_000_00,
            'payment_mode' => 'BANK',
            'bank_name' => 'Meezan Bank',
            'iban' => 'PK36MEZN0000111122223333',
            'eobi_enabled' => true,
            'pf_enabled' => true,
            'pf_employee_percent' => 5.0,
            'pf_employer_percent' => 5.0,
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);
        $emp2 = Employee::create([
            'employee_code' => 'EMP-P2',
            'name' => 'Bilal Raza',
            'base_salary_minor' => 80_000_00,
            'payment_mode' => 'CASH',
            'eobi_enabled' => false,
            'pf_enabled' => false,
            'status' => 'ACTIVE',
            'is_active' => true,
        ]);

        // Disburse a loan to emp1 (installment 10,000)
        app(EmployeeLoanService::class)->disburse([
            'employee_id' => $emp1->id,
            'disbursed_date' => '2026-12-05',
            'principal' => 50000,
            'installment' => 10000,
            'payment_method' => 'bank_transfer',
        ], $this->admin->id);

        // Add recurring Fuel Allowance for emp1 & Bonus for emp2
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/payroll/adjustments', [
                'employee_id' => $emp1->id,
                'period_year' => 2026,
                'period_month' => 12,
                'category' => 'FUEL',
                'direction' => 'EARNING',
                'title' => 'Monthly Fuel Allowance',
                'amount' => 15000,
                'is_recurring' => true,
                'is_taxable' => false,
            ])->assertCreated();

        // Add approved overtime (120 mins) for emp1
        HrAttendanceRecord::create([
            'employee_id' => $emp1->id,
            'attendance_date' => '2026-12-10',
            'status' => 'P',
            'overtime_minutes' => 120,
            'overtime_approved_minutes' => 120,
            'overtime_status' => 'APPROVED',
        ]);

        // STAGE 1: Generate Monthly Payroll (DRAFT, no GL yet)
        $gen = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/payroll/runs/generate', [
                'period_year' => 2026,
                'period_month' => 12,
                'posting_date' => '2026-12-28',
            ])->assertCreated();

        $runId = $gen->json('data.id');
        $this->assertEquals('GENERATED', $gen->json('data.stage'));
        $this->assertNull($gen->json('data.gl_transaction_id'));

        $item1 = PayrollItem::where('payroll_run_id', $runId)->where('employee_id', $emp1->id)->firstOrFail();
        $item2 = PayrollItem::where('payroll_run_id', $runId)->where('employee_id', $emp2->id)->firstOrFail();

        $this->assertGreaterThan(0, $item1->tax_deduction_minor);
        $this->assertGreaterThan(0, $item1->overtime_pay_minor);
        $this->assertEquals(370_00, $item1->eobi_deduction_minor);
        $this->assertEquals(7_500_00, $item1->pf_employee_minor);
        $this->assertEquals(10_000_00, $item1->loan_deduction_minor);

        // STAGE 2: HR Approval
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/payroll/runs/{$runId}/hr-approve")
            ->assertOk()
            ->assertJsonPath('data.stage', 'HR_APPROVED');

        // Hold emp2 before Finance & Distribution
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/payroll/items/{$item2->id}/hold", [
                'hold' => true,
                'reason' => 'Pending clearance form',
            ])->assertOk()
            ->assertJsonPath('data.payout_status', 'HELD');

        // STAGE 3: Finance Approval -> Posts balanced GL accrual & reduces loan remaining to 40,000
        $fin = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/payroll/runs/{$runId}/finance-approve")
            ->assertOk();
        $this->assertEquals('FINANCE_APPROVED', $fin->json('data.stage'));
        $this->assertNotNull($fin->json('data.gl_transaction_id'));

        // STAGE 4: Distribution -> Pays emp1 only; emp2 stays HELD
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/payroll/runs/{$runId}/distribute", [
                'payment_method' => 'bank_transfer',
                'payment_date' => '2026-12-30',
            ])->assertOk()
            ->assertJsonPath('data.stage', 'DISTRIBUTED');

        $this->assertEquals('DISTRIBUTED', $item1->fresh()->payout_status);
        $this->assertEquals('HELD', $item2->fresh()->payout_status);

        // STAGE 5: Release Held Salary for emp2 -> posts individual GL payout
        $rel = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/payroll/items/{$item2->id}/release", [
                'payment_method' => 'cash',
                'payment_date' => '2026-12-31',
                'reference' => 'CASH-REL-01',
            ])->assertOk();
        $this->assertEquals('DISTRIBUTED', $rel->json('data.payout_status'));
        $this->assertNotNull($rel->json('data.release_gl_transaction_id'));

        // Payslip PDF & Bank Advice CSV
        $pdf = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->get("/api/payroll/items/{$item1->id}/payslip/pdf")
            ->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $csv = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->get("/api/payroll/runs/{$runId}/bank-advice")
            ->assertOk();
        $this->assertStringContainsString('PK36MEZN0000111122223333', $csv->getContent());

        // Dashboard endpoint returns OK
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/payroll/dashboard')
            ->assertOk();

        // GL Reconciliation MUST be 100% HEALTHY with 0 zero-sum delta & 0 loan subledger delta!
        $report = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($report['healthy']);
        $this->assertEquals(0, $report['zero_sum']['delta_minor']);
        $this->assertEquals(0, $report['employee_loans_reconciliation']['delta_minor']);
    }
}
