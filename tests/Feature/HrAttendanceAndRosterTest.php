<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, HrAttendanceRecord, HrBiometricDevice, HrRoster, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt, Http};
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrAttendanceAndRosterTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.settings', 'hr.attendance', 'hr.ess'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Test Group', 'code' => 'TG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Apex Industries', 'code' => 'APEX']);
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

    public function test_weekly_roster_crud_and_3_tab_bulk_enrollment_workflow(): void
    {
        $emp1 = Employee::create(['employee_code' => 'E-01', 'name' => 'Ali Khan', 'biometric_code' => '501', 'status' => 'ACTIVE']);
        $emp2 = Employee::create(['employee_code' => 'E-02', 'name' => 'Sara Noor', 'biometric_code' => '502', 'status' => 'ACTIVE']);

        $rosterRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/rosters', [
                'code' => 'RST-DEV',
                'name' => 'Engineering 10-7 Roster',
                'grace_in_minutes' => 15,
                'grace_out_minutes' => 10,
                'weekly_schedule' => [
                    'mon' => ['off' => false, 'start' => '10:00', 'end' => '19:00'],
                    'tue' => ['off' => false, 'start' => '10:00', 'end' => '19:00'],
                    'wed' => ['off' => false, 'start' => '10:00', 'end' => '19:00'],
                    'thu' => ['off' => false, 'start' => '10:00', 'end' => '19:00'],
                    'fri' => ['off' => false, 'start' => '10:00', 'end' => '19:00'],
                    'sat' => ['off' => true],
                    'sun' => ['off' => true],
                ],
            ])->assertCreated();

        $rosterId = $rosterRes->json('data.id');

        // Both employees start in unassigned tab
        $ws1 = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("/api/hr/rosters/enrollments?roster_id={$rosterId}")
            ->assertOk();
        $this->assertCount(2, $ws1->json('data.unassigned'));
        $this->assertCount(0, $ws1->json('data.current_assigned'));

        // Bulk enroll both
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/rosters/enrollments/bulk', [
                'roster_id' => $rosterId,
                'employee_ids' => [$emp1->id, $emp2->id],
                'effective_from' => '2026-12-01',
            ])->assertOk()
            ->assertJsonPath('data.enrolled_count', 2);

        $ws2 = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("/api/hr/rosters/enrollments?roster_id={$rosterId}")
            ->assertOk();
        $this->assertCount(2, $ws2->json('data.current_assigned'));
        $this->assertCount(0, $ws2->json('data.unassigned'));
    }

    public function test_csv_punch_import_overtime_approval_grace_bank_and_leave_guard(): void
    {
        $emp = Employee::create(['employee_code' => 'E-10', 'name' => 'Omar Farooq', 'biometric_code' => '7001', 'status' => 'ACTIVE']);

        // 1. Pre-mark Dec 14 as approved Leave (LE) -> CSV punch must NOT overwrite it!
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/attendance/mark', [
                'employee_id' => $emp->id,
                'attendance_date' => '2026-12-14',
                'status' => 'LE',
                'remarks' => 'Approved Annual Leave',
            ])->assertOk();

        // 2. Import CSV with punches on Dec 14 (should be ignored due to Leave guard) + Dec 15 (with 90m OT) + duplicate row
        $csv = implode("\n", [
            'biometric_code,punch_time,direction',
            '7001,2026-12-14 09:00:00,IN',
            '7001,2026-12-15 08:55:00,IN',
            '7001,2026-12-15 08:55:00,IN', // duplicate
            '7001,2026-12-15 19:30:00,OUT', // 90 mins overtime beyond 18:00
        ]);

        $importRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/attendance/import-csv', ['csv_text' => $csv])
            ->assertOk();

        $this->assertEquals(3, $importRes->json('data.punches_imported'));
        $this->assertEquals(1, $importRes->json('data.duplicates_skipped'));

        // Dec 14 stayed LE (Approved Leave Guard worked!)
        $dec14 = HrAttendanceRecord::where('employee_id', $emp->id)->whereDate('attendance_date', '2026-12-14')->firstOrFail();
        $this->assertEquals('LE', $dec14->status);

        // Dec 15 is P with 90 mins PENDING overtime
        $dec15 = HrAttendanceRecord::where('employee_id', $emp->id)->whereDate('attendance_date', '2026-12-15')->firstOrFail();
        $this->assertEquals('P', $dec15->status);
        $this->assertEquals(90, $dec15->overtime_minutes);
        $this->assertEquals('PENDING', $dec15->overtime_status);

        // 3. Approve Overtime
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/overtime/{$dec15->id}/decide", [
                'decision' => 'APPROVED',
                'approved_minutes' => 90,
            ])->assertOk()
            ->assertJsonPath('data.overtime_status', 'APPROVED')
            ->assertJsonPath('data.overtime_approved_minutes', 90);

        // 4. Bulk update overall grace period
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/grace-periods/bulk', [
                'year' => 2026,
                'month' => 12,
                'total_minutes' => 90,
            ])->assertOk()
            ->assertJsonPath('data.updated_count', 1);
    }

    public function test_two_stage_time_adjustment_recalculates_attendance_on_hr_approval(): void
    {
        $emp = Employee::create(['employee_code' => 'E-20', 'name' => 'Zoya Ali', 'biometric_code' => '7002', 'status' => 'ACTIVE']);

        $adjRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/time-adjustments', [
                'employee_id' => $emp->id,
                'attendance_date' => '2026-12-15',
                'adjustment_type' => 'BOTH',
                'requested_check_in' => '09:02',
                'requested_check_out' => '18:05',
                'reason' => 'Missed punch during client onboarding',
            ])->assertCreated();

        $adjId = $adjRes->json('data.id');

        // Manager approves
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/time-adjustments/{$adjId}/decide", ['stage' => 'MANAGER', 'decision' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.manager_status', 'APPROVED')
            ->assertJsonPath('data.hr_status', 'PENDING');

        // HR approves -> attendance record is created/updated to P!
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/time-adjustments/{$adjId}/decide", ['stage' => 'HR', 'decision' => 'APPROVED'])
            ->assertOk()
            ->assertJsonPath('data.hr_status', 'APPROVED');

        $record = HrAttendanceRecord::where('employee_id', $emp->id)->whereDate('attendance_date', '2026-12-15')->firstOrFail();
        $this->assertEquals('P', $record->status);
        $this->assertEquals('ADJUSTMENT', $record->check_in_source);
    }

    public function test_zkteco_biotime_sync_handles_jwt_auth_and_ingests_punches(): void
    {
        $emp = Employee::create(['employee_code' => 'E-30', 'name' => 'Hamza Tariq', 'biometric_code' => '8088', 'status' => 'ACTIVE']);

        $device = HrBiometricDevice::create([
            'name' => 'HQ BioTime',
            'protocol' => 'ZKTECO_BIOTIME',
            'base_url' => 'http://biotime.local:8080',
            'username' => 'admin',
            'password_encrypted' => Crypt::encryptString('secret123'),
            'is_active' => true,
        ]);

        Http::fake([
            'http://biotime.local:8080/jwt-api-token-auth/' => Http::response(['token' => 'fresh-jwt-token'], 200),
            'http://biotime.local:8080/iclock/api/transactions/*' => Http::response([
                'data' => [
                    ['emp_code' => '8088', 'punch_time' => '2026-12-15 08:50:00'],
                    ['emp_code' => '8088', 'punch_time' => '2026-12-15 18:10:00'],
                ],
            ], 200),
        ]);

        $res = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/attendance/sync-biotime', [
                'device_id' => $device->id,
                'from_date' => '2026-12-15',
                'to_date' => '2026-12-15',
            ])->assertOk();

        $this->assertEquals(2, $res->json('data.punches_imported'));
        $record = HrAttendanceRecord::where('employee_id', $emp->id)->whereDate('attendance_date', '2026-12-15')->firstOrFail();
        $this->assertEquals('P', $record->status);
        $this->assertEquals('BIOMETRIC', $record->check_in_source);
    }
}
