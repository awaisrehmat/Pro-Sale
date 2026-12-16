<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, HrDepartment, HrSalaryRevision, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PayrollSalariesAndIncrementsTest extends TestCase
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
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Test Group', 'code' => 'TG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Alpha Corp', 'code' => 'ALP']);
        $this->admin = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->assignRole($adminRole);
        $this->admin->companies()->attach($this->company);

        app(CompanyContext::class)->set($this->company);

        $fy = FinancialYear::create([
            'company_id' => $this->company->id,
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'open',
        ]);
        app(FinancialYearContext::class)->set($fy);

        HrFoundationSeeder::seedForActiveCompany();
        HrFoundationSeeder::seedDemoEmployees($this->admin);

        Sanctum::actingAs($this->admin);
    }

    public function test_employee_salary_directory_single_increment_approval_and_letter_pdf(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];

        // 1. Directory returns employees with per-day/per-hour calculations and KPIs
        $dirRes = $this->withHeaders($headers)->getJson('/api/payroll/salaries')->assertOk();
        $this->assertGreaterThanOrEqual(6, $dirRes->json('data.summary.staff_count'));
        $first = $dirRes->json('data.data.0');
        $this->assertArrayHasKey('per_day_minor', $first);
        $this->assertArrayHasKey('per_hour_minor', $first);

        $emp = Employee::where('employee_code', 'EMP-004')->firstOrFail();
        $origBase = $emp->base_salary_minor;

        // 1b. Single Employee Salary Profile endpoint returns employee, rates, recurring components, and revisions
        $this->withHeaders($headers)
            ->getJson("/api/payroll/salaries/{$emp->id}")
            ->assertOk()
            ->assertJsonPath('data.employee.id', $emp->id)
            ->assertJsonStructure(['data' => ['employee', 'rates' => ['per_day_minor', 'per_hour_minor'], 'recurring_components', 'revisions']]);

        // 2. Immediate 10% Annual Increment + Stipend update
        $revRes = $this->withHeaders($headers)
            ->postJson("/api/payroll/salaries/{$emp->id}/revise", [
                'change_mode' => 'PERCENTAGE',
                'value' => 10,
                'new_stipend' => 5000,
                'revision_type' => 'ANNUAL_INCREMENT',
                'effective_date' => '2026-07-01',
                'apply_immediately' => true,
                'remarks' => 'Annual 10% merit increment',
            ])
            ->assertCreated();

        $revisionId = $revRes->json('data.id');
        $expectedNewBase = $origBase + (int) round($origBase * 0.10);
        $this->assertSame($expectedNewBase, $revRes->json('data.new_base_minor'));
        $this->assertSame('APPLIED', $revRes->json('data.status'));

        $emp->refresh();
        $this->assertSame($expectedNewBase, $emp->base_salary_minor);
        $this->assertSame(500_000, $emp->stipend_minor);
        $this->assertSame($expectedNewBase - $origBase, $emp->last_increment_minor);

        // 3. Official FPDF Increment Letter downloads valid PDF binary
        $pdfRes = $this->withHeaders($headers)->get("/api/payroll/salary-revisions/{$revisionId}/letter/pdf");
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

        // 4. Pending revision does NOT alter salary until approved
        $pendingRes = $this->withHeaders($headers)
            ->postJson("/api/payroll/salaries/{$emp->id}/revise", [
                'change_mode' => 'FIXED_AMOUNT',
                'value' => 15000,
                'revision_type' => 'PROMOTION',
                'effective_date' => '2026-08-01',
                'apply_immediately' => false,
                'remarks' => 'Promotion to Senior Lead',
            ])
            ->assertCreated();

        $pendingId = $pendingRes->json('data.id');
        $this->assertSame('PENDING', $pendingRes->json('data.status'));
        $emp->refresh();
        $this->assertSame($expectedNewBase, $emp->base_salary_minor);

        // Approve pending revision -> applies salary atomically
        $this->withHeaders($headers)
            ->postJson("/api/payroll/salary-revisions/{$pendingId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'APPLIED');

        $emp->refresh();
        $this->assertSame($expectedNewBase + 1_500_000, $emp->base_salary_minor);

        // 5. Rejecting a pending revision leaves salary unchanged
        $rejectTarget = $this->withHeaders($headers)
            ->postJson("/api/payroll/salaries/{$emp->id}/revise", [
                'change_mode' => 'NEW_SALARY',
                'value' => 300000,
                'revision_type' => 'ADJUSTMENT',
                'effective_date' => '2026-09-01',
                'apply_immediately' => false,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/payroll/salary-revisions/{$rejectTarget}/reject", ['reason' => 'Budget freeze'])
            ->assertOk()
            ->assertJsonPath('data.status', 'REJECTED');

        $emp->refresh();
        $this->assertSame($expectedNewBase + 1_500_000, $emp->base_salary_minor);
    }

    public function test_bulk_increment_dry_run_preview_and_atomic_department_execution(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];
        $finDept = HrDepartment::where('code', 'FIN')->firstOrFail();

        $finEmpsBefore = Employee::where('department_id', $finDept->id)
            ->whereIn('status', ['ACTIVE', 'PROBATION'])
            ->get()
            ->pluck('base_salary_minor', 'id')
            ->all();

        $this->assertNotEmpty($finEmpsBefore);

        // 1. Dry-run preview calculates cost impact without changing DB
        $preview = $this->withHeaders($headers)
            ->postJson('/api/payroll/salaries/bulk-increment', [
                'department_id' => $finDept->id,
                'change_mode' => 'PERCENTAGE',
                'value' => 15,
                'revision_type' => 'ANNUAL_INCREMENT',
                'effective_date' => '2026-07-01',
                'dry_run' => true,
            ])
            ->assertOk();

        $this->assertTrue($preview->json('data.dry_run'));
        $this->assertSame(count($finEmpsBefore), $preview->json('data.affected_count'));
        $this->assertGreaterThan(0, $preview->json('data.annual_delta_minor'));

        // Verify DB untouched after dry run
        foreach ($finEmpsBefore as $id => $origMinor) {
            $this->assertSame($origMinor, Employee::findOrFail($id)->base_salary_minor);
        }

        // 2. Commit bulk increment atomically
        $commit = $this->withHeaders($headers)
            ->postJson('/api/payroll/salaries/bulk-increment', [
                'department_id' => $finDept->id,
                'change_mode' => 'PERCENTAGE',
                'value' => 15,
                'revision_type' => 'ANNUAL_INCREMENT',
                'effective_date' => '2026-07-01',
                'dry_run' => false,
                'apply_immediately' => true,
                'remarks' => 'FY 2026-27 Finance Dept Increment',
            ])
            ->assertCreated();

        $batchCode = $commit->json('data.batch_code');
        $this->assertNotEmpty($batchCode);
        $this->assertSame(count($finEmpsBefore), HrSalaryRevision::where('batch_code', $batchCode)->count());

        foreach ($finEmpsBefore as $id => $origMinor) {
            $expected = $origMinor + (int) round($origMinor * 0.15);
            $this->assertSame($expected, Employee::findOrFail($id)->base_salary_minor);
        }
    }
}
