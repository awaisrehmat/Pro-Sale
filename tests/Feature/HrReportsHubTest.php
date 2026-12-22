<?php

namespace Tests\Feature;

use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService};
use App\Models\{Company, Employee, FinancialYear, Group, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, HrFoundationSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrReportsHubTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Company $company;

    private Company $secondCompany;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.reports', 'hr.settings', 'payroll.manage', 'reports.consolidated'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $this->group = Group::create(['name' => 'Reports Holding Group', 'code' => 'RHG']);
        $this->company = Company::create(['group_id' => $this->group->id, 'name' => 'Primary Corp', 'code' => 'PRI']);
        $this->secondCompany = Company::create(['group_id' => $this->group->id, 'name' => 'Sister Logistics', 'code' => 'SIS']);

        $this->admin = User::factory()->create(['group_id' => $this->group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->assignRole($adminRole);
        $this->admin->companies()->attach([$this->company->id, $this->secondCompany->id]);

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
        HrFoundationSeeder::seedDemoEmployees($this->admin);

        // Seed 1 employee in second company for Consolidated Group Rollup test
        app(CompanyContext::class)->set($this->secondCompany);
        FinancialYear::create([
            'company_id' => $this->secondCompany->id,
            'name' => '2026-2027',
            'start_date' => '2026-01-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
        HrFoundationSeeder::seedForActiveCompany();
        Employee::create([
            'employee_code' => 'SIS-001',
            'name' => 'Tariq Logistics',
            'status' => 'ACTIVE',
            'base_salary_minor' => 110_000_00,
            'is_active' => true,
        ]);

        // Restore active company to primary
        app(CompanyContext::class)->set($this->company);
        app(FinancialYearContext::class)->set($fy);

        Sanctum::actingAs($this->admin);
    }

    public function test_all_14_hr_and_payroll_reports_formula_safe_csv_and_consolidated_group_rollup(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];

        // Disburse 1 employee loan & generate 1 monthly payroll run so Bank Advice, Cash Sheet, Salary Sheet, and Loan Ledger have real rows
        $emp1 = Employee::where('employee_code', 'EMP-001')->firstOrFail();
        app(EmployeeLoanService::class)->disburse([
            'employee_id' => $emp1->id,
            'loan_type' => 'LOAN',
            'repayment_mode' => 'SALARY',
            'disbursed_date' => '2026-12-05',
            'principal' => 50000,
            'installment' => 10000,
            'payment_method' => 'bank_transfer',
        ], $this->admin->id);

        $run = app(PayrollService::class)->generateMonthlyRun([
            'period_year' => 2026,
            'period_month' => 12,
            'posting_date' => '2026-12-21',
        ], $this->admin->id);

        // 1. Metadata endpoint lists all 14 executive reports
        $metaRes = $this->withHeaders($headers)
            ->getJson('/api/hr/reports/meta')
            ->assertOk()
            ->assertJsonCount(14, 'data.catalog');

        $catalogKeys = collect($metaRes->json('data.catalog'))->pluck('key')->all();
        $this->assertCount(14, $catalogKeys);

        // 2. Every single report in the 14-report catalog executes cleanly and returns summary, columns, and rows
        foreach ($catalogKeys as $key) {
            $res = $this->withHeaders($headers)
                ->getJson("/api/hr/reports/{$key}?year=2026&month=12&payroll_run_id={$run->id}")
                ->assertOk()
                ->assertJsonPath('data.report.key', $key)
                ->assertJsonStructure(['data' => ['report', 'summary', 'columns', 'rows']]);

            if (in_array($key, ['employee-directory', 'department-hods', 'company-salary-sheet', 'bank-transfer-advice', 'cash-distribution-sheet', 'loan-recovery-ledger', 'leave-balances', 'warnings-and-appraisals'], true)) {
                $this->assertNotEmpty($res->json('data.rows'), "Expected non-empty rows for HR report: {$key}");
            }
        }

        // 3. Formula-safe CSV export neutralizes leading '=' Excel formula injection!
        $emp1->update(['name' => '=HYPERLINK("http://evil.test","Click")']);
        $csvRes = $this->withHeaders($headers)
            ->get('/api/hr/reports/employee-directory/csv')
            ->assertOk();

        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
        $csvBody = $csvRes->getContent();
        $this->assertStringContainsString('"\'=HYPERLINK', $csvBody);

        // 4. Consolidated Group HR & Payroll Rollup aggregates both companies in the group
        $consRes = $this->withHeaders($headers)
            ->getJson('/api/hr/reports-consolidated/workforce-payroll?year=2026&month=12')
            ->assertOk()
            ->assertJsonCount(2, 'data.rows');

        $activeSummary = collect($consRes->json('data.summary'))->firstWhere('key', 'active_staff');
        $this->assertSame(7, (int) ($activeSummary['value'] ?? 0)); // 6 in Primary + 1 in Sister Logistics
    }
}
