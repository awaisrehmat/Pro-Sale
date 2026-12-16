<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, HrAttendanceRecord, PayrollSession, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, HrFoundationSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PayrollSessionsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['payroll.manage', 'hr.view', 'hr.manage', 'hr.settings'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $role = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $role->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Session Group', 'code' => 'SG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Session Corp', 'code' => 'SCO']);
        $this->admin = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->assignRole($role);
        $this->admin->companies()->attach($this->company);

        app(CompanyContext::class)->set($this->company);
        $fy = FinancialYear::create([
            'company_id' => $this->company->id,
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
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

    public function test_session_lifecycle_scoping_locking_and_close_auto_opens_next_month(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];
        $emp = Employee::where('employee_code', 'EMP-001')->firstOrFail();

        // 1. Create & activate Oct 2026 session with custom cut-off window
        $octRes = $this->withHeaders($headers)
            ->postJson('/api/payroll/sessions', [
                'period_year' => 2026,
                'period_month' => 10,
                'start_date' => '2026-09-26',
                'end_date' => '2026-10-25',
                'activate' => true,
                'notes' => '26th-to-25th cut-off cycle',
            ])
            ->assertCreated();

        $octId = $octRes->json('data.id');
        $this->assertTrue($octRes->json('data.is_active'));
        $this->assertSame('PS-2026-10', $octRes->json('data.code'));

        // 1b. Opening a 2nd session while Oct 2026 is still active is strictly blocked (422)
        $this->withHeaders($headers)
            ->postJson('/api/payroll/sessions', [
                'period_year' => 2026,
                'period_month' => 11,
            ])
            ->assertStatus(422);

        $this->assertSame(1, PayrollSession::where('is_active', true)->count());
        $this->assertSame(1, PayrollSession::whereIn('status', ['OPEN', 'LOCKED'])->count());

        // 2. Record a Pay Component & a Salary Advance tagged to Oct 2026 session
        $this->withHeaders($headers)
            ->postJson('/api/payroll/adjustments', [
                'payroll_session_id' => $octId,
                'employee_id' => $emp->id,
                'period_year' => 2026,
                'period_month' => 10,
                'category' => 'BONUS',
                'direction' => 'EARNING',
                'title' => 'October Special Bonus',
                'amount' => 10000,
                'is_recurring' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.payroll_session_id', $octId);

        $this->withHeaders($headers)
            ->postJson('/api/employee-loans', [
                'payroll_session_id' => $octId,
                'employee_id' => $emp->id,
                'loan_type' => 'SALARY_ADVANCE',
                'repayment_mode' => 'SALARY',
                'disbursed_date' => '2026-10-10',
                'principal' => 15000,
                'payment_method' => 'cash',
            ])
            ->assertCreated()
            ->assertJsonPath('data.payroll_session_id', $octId);

        // 3. Locking session blocks adding pay components
        $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$octId}/lock")
            ->assertOk()
            ->assertJsonPath('data.status', 'LOCKED');

        $this->withHeaders($headers)
            ->postJson('/api/payroll/adjustments', [
                'payroll_session_id' => $octId,
                'employee_id' => $emp->id,
                'period_year' => 2026,
                'period_month' => 10,
                'category' => 'FINE',
                'direction' => 'DEDUCTION',
                'title' => 'Blocked Fine',
                'amount' => 1000,
            ])
            ->assertStatus(422);

        // 4. Unlock -> generate draft run -> closing while draft exists is blocked (422)
        $this->withHeaders($headers)->postJson("/api/payroll/sessions/{$octId}/unlock")->assertOk();

        $runId = $this->withHeaders($headers)
            ->postJson('/api/payroll/runs/generate', [
                'payroll_session_id' => $octId,
                'period_year' => 2026,
                'period_month' => 10,
                'posting_date' => '2026-10-31',
            ])
            ->assertCreated()
            ->assertJsonPath('data.payroll_session_id', $octId)
            ->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$octId}/close")
            ->assertStatus(422);

        // 5. Pipeline scoped to Oct session returns only Oct's run
        $pipeOct = $this->withHeaders($headers)
            ->getJson("/api/payroll/pipeline?payroll_session_id={$octId}")
            ->assertOk();
        $this->assertCount(1, $pipeOct->json('data.runs'));

        // 6. Finance-approve Oct run -> closing Oct succeeds & auto-opens Nov 2026 as single ACTIVE
        $this->withHeaders($headers)->postJson("/api/payroll/runs/{$runId}/hr-approve")->assertOk();
        $this->withHeaders($headers)->postJson("/api/payroll/runs/{$runId}/finance-approve")->assertOk();

        $closeRes = $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$octId}/close", ['open_next' => true])
            ->assertOk();

        $this->assertSame('CLOSED', $closeRes->json('data.closed_session.status'));
        $this->assertFalse($closeRes->json('data.closed_session.is_active'));
        $this->assertSame('PS-2026-11', $closeRes->json('data.next_session.code'));
        $this->assertTrue($closeRes->json('data.next_session.is_active'));

        // Pipeline scoped to newly opened Nov 2026 has 0 runs
        $novId = $closeRes->json('data.next_session.id');
        $pipeNov = $this->withHeaders($headers)
            ->getJson("/api/payroll/pipeline?payroll_session_id={$novId}")
            ->assertOk();
        $this->assertCount(0, $pipeNov->json('data.runs'));

        // Strictly one active/open session remains, and closed Oct rejects new writes
        $this->assertSame(1, PayrollSession::where('is_active', true)->count());
        $this->assertSame(1, PayrollSession::whereIn('status', ['OPEN', 'LOCKED'])->count());
        $this->withHeaders($headers)
            ->postJson('/api/payroll/adjustments', [
                'payroll_session_id' => $octId,
                'employee_id' => $emp->id,
                'period_year' => 2026,
                'period_month' => 10,
                'category' => 'BONUS',
                'direction' => 'EARNING',
                'title' => 'Late Bonus Into Closed Session',
                'amount' => 5000,
            ])
            ->assertStatus(422);

        // 7. Close Only (open_next = false) leaves active_session = null cleanly,
        //    GET /api/payroll/sessions returns 200 OK with suggested_next = 2026-12 (NOT 422!)
        $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$novId}/close", ['open_next' => false])
            ->assertOk()
            ->assertJsonPath('data.next_session', null);

        $this->withHeaders($headers)
            ->getJson('/api/payroll/sessions')
            ->assertOk()
            ->assertJsonPath('data.active_session', null)
            ->assertJsonPath('data.suggested_next.period_year', 2026)
            ->assertJsonPath('data.suggested_next.period_month', 12);

        // Opening the suggested next period succeeds immediately
        $this->withHeaders($headers)
            ->postJson('/api/payroll/sessions', [
                'period_year' => 2026,
                'period_month' => 12,
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_active', true);
    }

    public function test_session_close_deduction_methods_and_hr_configuration_policies(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];
        $emp1 = Employee::where('employee_code', 'EMP-001')->firstOrFail();
        $emp2 = Employee::where('employee_code', 'EMP-002')->firstOrFail();

        // 1. Update Organization-wide HR Policies (and verify leave type quota sync)
        $this->withHeaders($headers)
            ->putJson('/api/hr/settings/configuration', [
                'gratuity_start_days' => 365,
                'max_loan_salary_multiplier' => 2.5,
                'max_loan_installments' => 10,
                'minutes_per_deduction' => 120,
                'late_days_per_deduction' => 3,
                'default_annual_leaves' => 16,
                'default_sick_leaves' => 10,
                'default_casual_leaves' => 8,
                'default_deduction_method' => 'EXCEPT',
            ])
            ->assertOk()
            ->assertJsonPath('data.default_annual_leaves', 16)
            ->assertJsonPath('data.default_deduction_method', 'EXCEPT');

        $this->assertSame(16, (int) \App\Models\HrLeaveType::where('code', 'AL')->value('annual_quota'));
        $this->assertSame(10, (int) \App\Models\HrLeaveType::where('code', 'SL')->value('annual_quota'));
        $this->assertSame(8, (int) \App\Models\HrLeaveType::where('code', 'CL')->value('annual_quota'));

        // 1b. Loan exceeding max_loan_salary_multiplier (2.5x) or max_loan_installments (10) is blocked (422)
        $tooBigPrincipal = (int) ceil(($emp1->base_salary_minor / 100) * 3);
        $this->withHeaders($headers)
            ->postJson('/api/employee-loans', [
                'employee_id' => $emp1->id,
                'loan_type' => 'LOAN',
                'repayment_mode' => 'SALARY',
                'disbursed_date' => '2026-12-05',
                'principal' => $tooBigPrincipal,
                'installment' => (int) ceil($tooBigPrincipal / 5),
                'payment_method' => 'bank_transfer',
            ])
            ->assertStatus(422);

        $this->withHeaders($headers)
            ->postJson('/api/employee-loans', [
                'employee_id' => $emp1->id,
                'loan_type' => 'LOAN',
                'repayment_mode' => 'SALARY',
                'disbursed_date' => '2026-12-05',
                'principal' => 120000,
                'installment' => 5000, // 24 months > 10 max installments
                'payment_method' => 'bank_transfer',
            ])
            ->assertStatus(422);

        // 2. Open Dec 2026 session & mark BOTH emp1 and emp2 absent on Dec 3 & Dec 4
        $decId = $this->withHeaders($headers)
            ->postJson('/api/payroll/sessions', [
                'period_year' => 2026,
                'period_month' => 12,
            ])
            ->assertCreated()
            ->json('data.id');

        foreach ([$emp1, $emp2] as $e) {
            foreach (['2026-12-03', '2026-12-04'] as $dt) {
                HrAttendanceRecord::updateOrCreate(
                    ['employee_id' => $e->id, 'attendance_date' => $dt],
                    ['status' => 'A']
                );
            }
        }

        // 3. ONLY mode without selecting employees fails validation (422)
        $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$decId}/close", [
                'deduction_method' => 'ONLY',
                'deduction_employee_ids' => [],
                'generate_payroll' => true,
            ])
            ->assertStatus(422);

        // 4. Close attendance with ONLY emp1 + auto-generate Stage 1 payroll -> emp1 deducted, emp2 has 0 attendance deduction!
        $res = $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$decId}/close", [
                'deduction_method' => 'ONLY',
                'deduction_employee_ids' => [$emp1->id],
                'generate_payroll' => true,
                'posting_date' => '2026-12-31',
            ])
            ->assertOk();

        $this->assertSame('LOCKED', $res->json('data.closed_session.status'));
        $this->assertSame('ONLY', $res->json('data.closed_session.deduction_method'));
        $items = collect($res->json('data.generated_run.items'));

        $emp1Item = $items->firstWhere('employee_id', $emp1->id);
        $emp2Item = $items->firstWhere('employee_id', $emp2->id);
        $this->assertGreaterThan(0, $emp1Item['attendance_deduction_minor']);
        $this->assertSame(0, $emp2Item['attendance_deduction_minor']);
    }
}
