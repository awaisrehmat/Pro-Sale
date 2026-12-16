<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, PayrollSession, User};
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

        // 1b. Attempting to open a 2nd session while Oct 2026 is still active is strictly blocked (422)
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

        // 3. Locking session blocks adding pay components or generating runs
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

        // 6. Finance-approve Oct run -> now closing Oct succeeds and auto-opens Nov 2026 as ACTIVE!
        $this->withHeaders($headers)->postJson("/api/payroll/runs/{$runId}/hr-approve")->assertOk();
        $this->withHeaders($headers)->postJson("/api/payroll/runs/{$runId}/finance-approve")->assertOk();

        $closeRes = $this->withHeaders($headers)
            ->postJson("/api/payroll/sessions/{$octId}/close", ['open_next' => true])
            ->assertOk();

        $this->assertSame('CLOSED', $closeRes->json('data.closed_session.status'));
        $this->assertFalse($closeRes->json('data.closed_session.is_active'));
        $this->assertSame('PS-2026-11', $closeRes->json('data.next_session.code'));
        $this->assertTrue($closeRes->json('data.next_session.is_active'));

        // Pipeline scoped to newly opened Nov 2026 has 0 runs (clean isolation from Oct!)
        $novId = $closeRes->json('data.next_session.id');
        $pipeNov = $this->withHeaders($headers)
            ->getJson("/api/payroll/pipeline?payroll_session_id={$novId}")
            ->assertOk();
        $this->assertCount(0, $pipeNov->json('data.runs'));

        // Strictly one active / open session remains after rollover, and closed Oct rejects new writes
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
    }
}
