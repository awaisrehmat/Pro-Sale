<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, HrAttendanceRecord, HrLeaveBalance, HrLeaveType, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrLeaveManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.leaves', 'hr.leaves.approve', 'hr.ess'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Leave Group', 'code' => 'LG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Leave Corp', 'code' => 'LVCO']);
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

        HrFoundationSeeder::seedForActiveCompany();
        Sanctum::actingAs($this->admin);
    }

    public function test_leave_guards_enforce_gender_overlap_balance_and_sync_attendance_on_hr_approval(): void
    {
        $male = Employee::create(['employee_code' => 'LV-M1', 'name' => 'Bilal Ahmad', 'gender' => 'MALE', 'status' => 'ACTIVE']);
        $female = Employee::create(['employee_code' => 'LV-F1', 'name' => 'Hina Tariq', 'gender' => 'FEMALE', 'status' => 'ACTIVE']);

        $maternity = HrLeaveType::where('code', 'ML')->firstOrFail();
        $casual = HrLeaveType::where('code', 'CL')->firstOrFail();

        // 1. Allocate annual balances
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/leave-balances/allocate', ['year' => 2026])
            ->assertOk();

        // 2. Gender Guard: Male employee CANNOT apply for Maternity Leave (ML)
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/leaves', [
                'employee_id' => $male->id,
                'leave_type_id' => $maternity->id,
                'from_date' => '2026-12-21',
                'to_date' => '2026-12-24',
                'reason' => 'Invalid maternity test',
            ])->assertStatus(422);

        // 3. Apply 2-day Casual Leave for female employee (Mon Dec 21 - Tue Dec 22)
        $applyRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/leaves', [
                'employee_id' => $female->id,
                'leave_type_id' => $casual->id,
                'from_date' => '2026-12-21',
                'to_date' => '2026-12-22',
                'reason' => 'Family event',
            ])->assertCreated();

        $leaveId = $applyRes->json('data.id');
        $this->assertEquals(2.0, (float) $applyRes->json('data.total_days'));

        // Balance pending increased by 2, remaining reduced from 10 -> 8
        $bal = HrLeaveBalance::where('employee_id', $female->id)->where('leave_type_id', $casual->id)->where('year', 2026)->firstOrFail();
        $this->assertEquals(2.0, (float) $bal->pending_days);
        $this->assertEquals(8.0, (float) $bal->remaining_days);

        // 4. Date Overlap Guard blocks overlapping leave request
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/leaves', [
                'employee_id' => $female->id,
                'leave_type_id' => $casual->id,
                'from_date' => '2026-12-22',
                'to_date' => '2026-12-23',
                'reason' => 'Overlapping request',
            ])->assertStatus(422);

        // 5. HOD Approve -> HR Approve -> Attendance automatically marked LE!
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/leaves/{$leaveId}/decide", ['stage' => 'HOD', 'decision' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.status', 'HOD_APPROVED');

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/leaves/{$leaveId}/decide", ['stage' => 'HR', 'decision' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');

        $bal->refresh();
        $this->assertEquals(0.0, (float) $bal->pending_days);
        $this->assertEquals(2.0, (float) $bal->used_days);
        $this->assertEquals(8.0, (float) $bal->remaining_days);

        // Both Dec 21 & Dec 22 are now marked LE in Attendance Ledger!
        $this->assertEquals(
            2,
            HrAttendanceRecord::where('employee_id', $female->id)->where('status', 'LE')->count()
        );

        // 6. Cancelling restores balance back to 10
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/leaves/{$leaveId}/cancel", ['reason' => 'Plans changed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $bal->refresh();
        $this->assertEquals(0.0, (float) $bal->used_days);
        $this->assertEquals(10.0, (float) $bal->remaining_days);
    }

    public function test_leave_balances_matrix_and_carry_forward(): void
    {
        $emp = Employee::create(['employee_code' => 'LV-CF1', 'name' => 'Sana Malik', 'gender' => 'FEMALE', 'status' => 'ACTIVE']);
        $annual = HrLeaveType::where('code', 'AL')->firstOrFail();

        // Assign 2025 balance with 10 remaining (max_carry_forward on AL is 7)
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/leave-balances/assign', [
                'employee_id' => $emp->id,
                'leave_type_id' => $annual->id,
                'year' => 2025,
                'allocated_days' => 10,
                'carry_forward_days' => 0,
            ])->assertOk();

        // Allocate 2026 with carry_forward=true -> caps carry-forward at 7 -> 14 + 7 = 21 total!
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/leave-balances/allocate', [
                'year' => 2026,
                'carry_forward' => true,
            ])->assertOk();

        $bal2026 = HrLeaveBalance::where('employee_id', $emp->id)->where('leave_type_id', $annual->id)->where('year', 2026)->firstOrFail();
        $this->assertEquals(7.0, (float) $bal2026->carry_forward_days);
        $this->assertEquals(21.0, (float) $bal2026->remaining_days);

        // Matrix API returns OK
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/leave-balances?year=2026')
            ->assertOk()
            ->assertJsonPath('data.rows.0.quotas.AL.remaining', 21);
    }
}
