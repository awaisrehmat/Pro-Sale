<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Domain\Payroll\Services\EmployeeLoanService;
use App\Models\{
    ChartOfAccount,
    Company,
    Employee,
    EmployeeLoanRepayment,
    FinancialYear,
    Group,
    HrFinalSettlement,
    HrLeaveBalance,
    LedgerEntry,
    User,
};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, HrFoundationSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrFinalSettlementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.settings', 'hr.leaves', 'hr.ess', 'payroll.manage', 'gl.view'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Settlement Test Group', 'code' => 'STG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Apex Enterprise Ltd', 'code' => 'APX']);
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

    public function test_gratuity_eligibility_clearance_gates_loan_recovery_split_gl_payout_and_reconciliation(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];

        // 1. Probation employee (EMP-005, < 365 days tenure) is ineligible for gratuity under default 365-day policy
        $shortTenureEmp = Employee::where('employee_code', 'EMP-005')->firstOrFail();
        $this->withHeaders($headers)
            ->postJson('/api/hr/final-settlements/preview', [
                'employee_id' => $shortTenureEmp->id,
                'exit_type' => 'RESIGNATION',
                'last_working_date' => now()->toDateString(),
            ])
            ->assertOk()
            ->assertJsonPath('data.gratuity_eligible', false)
            ->assertJsonPath('data.gratuity_minor', 0);

        // 2. Permanent employee (EMP-003, 2 yrs tenure, PKR 175,000 base) with an active PKR 60,000 loan
        $emp = Employee::where('employee_code', 'EMP-003')->firstOrFail();
        $loan = app(EmployeeLoanService::class)->disburse([
            'employee_id' => $emp->id,
            'loan_type' => 'LOAN',
            'repayment_mode' => 'SALARY',
            'disbursed_date' => '2026-12-01',
            'principal' => 60000,
            'installment' => 10000,
            'payment_method' => 'bank_transfer',
        ], $this->admin->id);
        $this->assertSame(6_000_000, $loan->remaining_minor);

        // Link ESS user to EMP-003 to verify ESS Final Settlement & Experience Certificate access
        $essRole = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);
        $essRole->syncPermissions([Permission::where(['name' => 'hr.ess', 'guard_name' => 'sanctum'])->firstOrFail()]);
        $essUser = User::factory()->create(['group_id' => $this->company->group_id, 'is_active' => true]);
        $essUser->assignRole($essRole);
        $essUser->companies()->attach($this->company);
        $emp->update(['user_id' => $essUser->id]);

        // 3. Initiate Resignation Final Settlement (20 days notice served out of 30 -> 10 days notice shortfall)
        $storeRes = $this->withHeaders($headers)
            ->postJson('/api/hr/final-settlements', [
                'employee_id' => $emp->id,
                'exit_type' => 'RESIGNATION',
                'notice_date' => '2026-12-01',
                'last_working_date' => '2026-12-21',
                'notice_period_days' => 30,
                'unpaid_salary_days' => 21,
                'other_earnings' => 10000,
                'tax_deduction' => 5000,
                'exit_reason' => 'Relocating abroad',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'INITIATED')
            ->assertJsonPath('data.gratuity_eligible', true)
            ->assertJsonPath('data.notice_shortfall_days', 10)
            ->assertJsonPath('data.loan_recovery_minor', 6_000_000)
            ->assertJsonCount(4, 'data.clearances');

        $settlementId = $storeRes->json('data.id');
        $clearances = $storeRes->json('data.clearances');

        // 4. Hard Governance Gate: Finance Approval MUST fail (422) while any department clearance is PENDING
        $this->withHeaders($headers)
            ->postJson("/api/hr/final-settlements/{$settlementId}/approve")
            ->assertStatus(422);

        // 5. Sign off IT Clearance with PKR 4,000 unreturned accessory penalty -> updates other_deductions_minor
        $itClearance = collect($clearances)->firstWhere('department_code', 'IT');
        $clrRes = $this->withHeaders($headers)
            ->postJson("/api/hr/final-settlements/clearances/{$itClearance['id']}", [
                'status' => 'CLEARED',
                'asset_deduction' => 4000,
                'remarks' => 'Laptop returned; USB-C dock missing',
            ])
            ->assertOk()
            ->assertJsonPath('data.other_deductions_minor', 400_000);

        $netBeforeApprove = (int) $clrRes->json('data.net_payable_minor');
        $this->assertGreaterThan(0, $netBeforeApprove);

        // Clear remaining 3 gates
        $this->withHeaders($headers)
            ->postJson("/api/hr/final-settlements/{$settlementId}/clear-all")
            ->assertOk()
            ->assertJsonPath('data.all_cleared', true);

        // 6. Finance Approve -> recovers active loan, updates leave balance, transitions employee to RESIGNED, posts GL Accrual
        $approveRes = $this->withHeaders($headers)
            ->postJson("/api/hr/final-settlements/{$settlementId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        $this->assertNotNull($approveRes->json('data.gl_transaction_id'));

        $loan->refresh();
        $this->assertSame(0, $loan->remaining_minor);
        $this->assertSame('SETTLED', $loan->status);

        $rep = EmployeeLoanRepayment::where('employee_loan_id', $loan->id)->where('source', 'SETTLEMENT')->first();
        $this->assertNotNull($rep);
        $this->assertSame(6_000_000, $rep->amount_minor);
        $this->assertSame($approveRes->json('data.gl_transaction_id'), $rep->gl_transaction_id);

        $emp->refresh();
        $this->assertSame('RESIGNED', $emp->status);
        $this->assertFalse((bool) $emp->is_active);
        $this->assertDatabaseHas('hr_employee_status_logs', [
            'employee_id' => $emp->id,
            'to_status' => 'RESIGNED',
        ]);

        // Encashable Annual Leave balance is consumed
        $alBal = HrLeaveBalance::where('employee_id', $emp->id)
            ->where('year', 2026)
            ->whereHas('leaveType', fn ($q) => $q->where('code', 'AL'))
            ->firstOrFail();
        $this->assertEquals(0.0, max(0.0, (float) $alBal->allocated_days + (float) $alBal->carry_forward_days - (float) $alBal->used_days));

        // 7. Split Bank + Cash Disbursement: reject mismatched split (422), then post exact 70% Bank + 30% Cash split
        $netPayableMinor = (int) $approveRes->json('data.net_payable_minor');
        $this->withHeaders($headers)
            ->postJson("/api/hr/final-settlements/{$settlementId}/disburse", [
                'paid_bank' => 1000,
                'paid_cash' => 500,
                'payment_date' => '2026-12-22',
            ])
            ->assertStatus(422);

        $cashMinor = 5_000_000; // PKR 50,000 in Cash
        $bankMinor = $netPayableMinor - $cashMinor;
        $this->assertGreaterThan(0, $bankMinor);

        $payRes = $this->withHeaders($headers)
            ->postJson("/api/hr/final-settlements/{$settlementId}/disburse", [
                'paid_bank' => round($bankMinor / 100, 2),
                'paid_cash' => round($cashMinor / 100, 2),
                'payment_date' => '2026-12-22',
                'payment_reference' => 'IBFT-FNS-0001',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'PAID')
            ->assertJsonPath('data.paid_bank_minor', $bankMinor)
            ->assertJsonPath('data.paid_cash_minor', $cashMinor);

        $this->assertNotNull($payRes->json('data.payment_gl_transaction_id'));

        // Verify NET_SALARY_PAYABLE sub-ledger for EMP-003 closes to exact 0
        $payableAcc = ChartOfAccount::where('system_tag', SystemAccountTag::NET_SALARY_PAYABLE->value)->firstOrFail();
        $empPayableDelta = (int) LedgerEntry::where('account_id', $payableAcc->id)
            ->where('subledger_type', 'EMPLOYEE')
            ->where('subledger_id', $emp->id)
            ->selectRaw('COALESCE(SUM(credit_minor) - SUM(debit_minor), 0) as net')
            ->value('net');
        $this->assertSame(0, $empPayableDelta);

        // Verify full company General Ledger + Employee Loans 1:1 Control Reconciliation + SHA-256 chain is 100% HEALTHY!
        $reconciliation = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($reconciliation['healthy'], json_encode($reconciliation));

        // 8. Official FPDF Final Settlement Statement & Experience Certificate
        $stmtPdf = $this->withHeaders($headers)->get("/api/hr/final-settlements/{$settlementId}/statement/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $stmtPdf->getContent());

        $expPdf = $this->withHeaders($headers)->get("/api/hr/final-settlements/{$settlementId}/experience-letter/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $expPdf->getContent());

        // 9. ESS Portal access for departed employee + 403 cross-employee guard
        Sanctum::actingAs($essUser);
        $this->withHeaders($headers)
            ->getJson('/api/hr/me/final-settlements')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeaders($headers)
            ->get("/api/hr/me/final-settlements/{$settlementId}/experience-letter/pdf")
            ->assertOk();

        // Another employee's ESS user cannot access EMP-003's settlement PDF
        $otherEmp = Employee::where('employee_code', 'EMP-004')->firstOrFail();
        $otherUser = User::factory()->create(['group_id' => $this->company->group_id, 'is_active' => true]);
        $otherUser->assignRole($essRole);
        $otherUser->companies()->attach($this->company);
        $otherEmp->update(['user_id' => $otherUser->id]);

        Sanctum::actingAs($otherUser);
        $this->withHeaders($headers)
            ->get("/api/hr/me/final-settlements/{$settlementId}/statement/pdf")
            ->assertForbidden();
    }
}
