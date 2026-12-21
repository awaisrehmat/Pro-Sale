<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Domain\Payroll\Services\PayrollSessionService;
use App\Models\{
    Company,
    Employee,
    FinancialYear,
    Group,
    HrPayrollAdjustment,
    User,
};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, HrFoundationSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrFuelManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.settings', 'hr.ess', 'payroll.manage', 'gl.view'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Fuel Test Group', 'code' => 'FTG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Fleet & ERP Ltd', 'code' => 'FLT']);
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
        HrFoundationSeeder::seedDemoEmployees($this->admin);

        Sanctum::actingAs($this->admin);
    }

    public function test_fuel_rates_allowances_payroll_sync_multi_slip_bills_gl_reimbursement_voucher_pdf_and_ess(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];

        // Ensure active payroll session exists
        $session = app(PayrollSessionService::class)->ensureActive($this->admin->id);

        // 1. Update live Petrol / Diesel / HOBC rates
        $this->withHeaders($headers)
            ->postJson('/api/hr/fuel/rates', [
                'petrol_rate' => 275.50,
                'diesel_rate' => 282.00,
                'hobc_rate' => 315.00,
                'effective_date' => '2026-12-15',
                'remarks' => 'OGRA mid-month rate adjustment',
            ])
            ->assertCreated()
            ->assertJsonPath('data.petrol_rate_minor', 27550)
            ->assertJsonPath('data.is_current', true);

        // 2. Bulk assign Petrol allowance to EMP-003 and EMP-005
        $emp3 = Employee::where('employee_code', 'EMP-003')->firstOrFail();
        $emp5 = Employee::where('employee_code', 'EMP-005')->firstOrFail();

        $this->withHeaders($headers)
            ->postJson('/api/hr/fuel/allowances', [
                'employee_ids' => [$emp3->id, $emp5->id],
                'fuel_type' => 'PETROL',
                'monthly_liters' => 60,
                'settlement_mode' => 'HYBRID',
                'status' => 'APPROVED',
            ])
            ->assertCreated()
            ->assertJsonPath('data.assigned_count', 2);

        // 3. Sync approved payroll-mode allowances to active Payroll Session (idempotent!)
        $syncRes = $this->withHeaders($headers)
            ->postJson('/api/hr/fuel/sync-payroll', ['payroll_session_id' => $session->id])
            ->assertOk();
        $this->assertGreaterThanOrEqual(4, $syncRes->json('data.synced_count'));

        // Re-running sync updates existing lines rather than duplicating
        $countBefore = HrPayrollAdjustment::where('payroll_session_id', $session->id)->where('category', 'FUEL')->count();
        $this->withHeaders($headers)->postJson('/api/hr/fuel/sync-payroll', ['payroll_session_id' => $session->id])->assertOk();
        $countAfter = HrPayrollAdjustment::where('payroll_session_id', $session->id)->where('category', 'FUEL')->count();
        $this->assertSame($countBefore, $countAfter);

        // 4. Submit multi-slip Fuel Bill exceeding EMP-003's 60L quota (40L + 30L = 70L -> exceeds_quota = true)
        $billRes = $this->withHeaders($headers)
            ->postJson('/api/hr/fuel/bills', [
                'employee_id' => $emp3->id,
                'bill_date' => '2026-12-18',
                'fuel_type' => 'PETROL',
                'narration' => 'Client deployment visits',
                'items' => [
                    ['receipt_no' => 'R-101', 'station' => 'PSO', 'odometer_km' => 12000, 'liters' => 40],
                    ['receipt_no' => 'R-102', 'station' => 'Shell', 'odometer_km' => 12450, 'liters' => 30],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_liters', 70)
            ->assertJsonPath('data.exceeds_quota', true)
            ->assertJsonPath('data.status', 'PENDING');

        $billId = $billRes->json('data.id');
        $expectedMinor = (int) round(70 * 27550);
        $this->assertSame($expectedMinor, $billRes->json('data.total_amount_minor'));

        // Approve & settle directly via BANK -> posts balanced GL entry & stays 100% reconciled!
        $this->withHeaders($headers)->postJson("/api/hr/fuel/bills/{$billId}/approve")->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $settleRes = $this->withHeaders($headers)
            ->postJson("/api/hr/fuel/bills/{$billId}/settle", [
                'payout_channel' => 'BANK',
                'payment_date' => '2026-12-19',
                'reference' => 'IBFT-FUEL-101',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'PAID')
            ->assertJsonPath('data.payout_channel', 'BANK');

        $this->assertNotNull($settleRes->json('data.gl_transaction_id'));

        $reconciliation = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($reconciliation['healthy'], json_encode($reconciliation));

        // 5. Fuel Bill Voucher FPDF renders valid PDF binary
        $pdfRes = $this->withHeaders($headers)->get("/api/hr/fuel/bills/{$billId}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

        // 6. ESS Fuel Portal: employee can view quota & submit claim, and gets 403 on another employee's bill PDF
        $essRole = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);
        $essRole->syncPermissions([Permission::where(['name' => 'hr.ess', 'guard_name' => 'sanctum'])->firstOrFail()]);
        $essUser = User::factory()->create(['group_id' => $this->company->group_id, 'is_active' => true]);
        $essUser->assignRole($essRole);
        $essUser->companies()->attach($this->company);
        $emp5->update(['user_id' => $essUser->id]);

        Sanctum::actingAs($essUser);

        $this->withHeaders($headers)
            ->getJson('/api/hr/me/fuel')
            ->assertOk()
            ->assertJsonPath('data.quota.allowed_liters', 60);

        $essBill = $this->withHeaders($headers)
            ->postJson('/api/hr/me/fuel/bills', [
                'bill_date' => '2026-12-20',
                'items' => [['receipt_no' => 'ESS-01', 'station' => 'Total', 'liters' => 15]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'PENDING');

        $this->withHeaders($headers)->get("/api/hr/me/fuel/bills/{$essBill->json('data.id')}/pdf")->assertOk();
        $this->withHeaders($headers)->get("/api/hr/me/fuel/bills/{$billId}/pdf")->assertForbidden();
    }
}
