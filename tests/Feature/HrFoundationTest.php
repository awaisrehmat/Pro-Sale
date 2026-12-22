<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, HrDepartment, HrLeaveType, HrShift, HrTaxSlab, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.settings', 'hr.ess'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());
        $empRole = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);
        $empRole->syncPermissions(['hr.ess']);

        $this->group = Group::create(['name' => 'Enterprise Group', 'code' => 'ENT']);
        $this->company = Company::create(['group_id' => $this->group->id, 'name' => 'Alpha Corp', 'code' => 'ALPHA']);
        $this->admin = User::factory()->create(['group_id' => $this->group->id, 'is_group_admin' => true, 'is_active' => true]);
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

        Sanctum::actingAs($this->admin);
    }

    public function test_hr_foundation_seeder_is_idempotent_and_populates_defaults(): void
    {
        HrFoundationSeeder::seedForActiveCompany();
        HrFoundationSeeder::seedForActiveCompany();

        $this->assertEquals(6, HrDepartment::count());
        $this->assertEquals(2, HrShift::count());
        $this->assertEquals(7, HrLeaveType::count());
        $this->assertEquals(6, HrTaxSlab::where('fiscal_year_label', '2026-2027')->count());
        $this->assertDatabaseHas('hr_leave_types', ['code' => 'ML', 'gender_restriction' => 'FEMALE']);
    }

    public function test_employee_360_lifecycle_documents_alerts_and_certificate_pdf(): void
    {
        Storage::fake('public');
        HrFoundationSeeder::seedForActiveCompany();

        $dept = HrDepartment::where('code', 'IT')->firstOrFail();
        $shift = HrShift::where('code', 'GEN')->firstOrFail();

        // 1. Onboard employee with ESS portal account + expiring CNIC + upcoming probation end
        $createRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/employees', [
                'employee_code' => 'EMP-101',
                'name' => 'Fatima Tariq',
                'father_or_spouse_name' => 'Tariq Mahmood',
                'cnic' => '35202-1234567-2',
                'cnic_expiry_date' => now()->addDays(12)->toDateString(),
                'gender' => 'FEMALE',
                'email' => 'fatima.tariq@alpha.test',
                'phone' => '0300-5551234',
                'department_id' => $dept->id,
                'shift_id' => $shift->id,
                'biometric_code' => '9001',
                'employment_type' => 'PROBATION',
                'joining_date' => now()->subDays(80)->toDateString(),
                'probation_end_date' => now()->addDays(10)->toDateString(),
                'status' => 'PROBATION',
                'base_salary' => 150000,
                'payment_mode' => 'BANK',
                'bank_name' => 'Meezan Bank',
                'eobi_enabled' => true,
                'pf_enabled' => true,
                'pf_employee_percent' => 5,
                'pf_employer_percent' => 5,
                'create_portal_account' => true,
                'portal_password' => 'SecretPass#2026',
            ]);

        $createRes->assertCreated();
        $empId = $createRes->json('data.id');
        $this->assertNotNull($createRes->json('data.user_id'));

        // 2. Add qualification, experience, and expiring contract document
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/employees/{$empId}/qualifications", [
                'degree' => 'MS Computer Science',
                'institution' => 'LUMS',
                'passing_year' => 2022,
            ])->assertCreated();

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/employees/{$empId}/experiences", [
                'organization' => 'Systems Ltd',
                'job_title' => 'Software Engineer',
                'from_date' => '2022-07-01',
                'to_date' => '2025-12-31',
            ])->assertCreated();

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->post("/api/hr/employees/{$empId}/documents", [
                'document_type' => 'CONTRACT',
                'title' => 'Employment Agreement',
                'expiry_date' => now()->addDays(20)->toDateString(),
                'file' => UploadedFile::fake()->create('contract.pdf', 120, 'application/pdf'),
            ])->assertCreated();

        // 3. Dashboard flags CNIC, probation, and document expiry alerts
        $dashRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/dashboard');
        $dashRes->assertOk();
        $categories = collect($dashRes->json('data.alerts'))->pluck('category')->all();
        $this->assertContains('CNIC', $categories);
        $this->assertContains('PROBATION', $categories);
        $this->assertContains('DOCUMENT', $categories);

        // 4. Confirm probation -> ACTIVE and check audit log
        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson("/api/hr/employees/{$empId}/status", [
                'status' => 'ACTIVE',
                'effective_date' => now()->toDateString(),
                'reason' => 'Confirmed after successful probation review',
            ])->assertOk();

        $profileRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson("/api/hr/employees/{$empId}");
        $profileRes->assertOk()
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonCount(2, 'data.status_logs')
            ->assertJsonCount(1, 'data.qualifications')
            ->assertJsonCount(1, 'data.experiences')
            ->assertJsonCount(1, 'data.documents');

        // 5. Generate Employment Certificate PDF
        $pdfRes = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->get("/api/hr/employees/{$empId}/certificate/pdf?include_salary=1");
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // 6. Verify Employee Self-Service login & RBAC guard
        $essUser = User::where('email', 'fatima.tariq@alpha.test')->firstOrFail();
        $this->assertTrue($essUser->hasRole('Employee'));
        Sanctum::actingAs($essUser);

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/me')
            ->assertOk()
            ->assertJsonPath('data.employee_code', 'EMP-101');

        $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/dashboard')
            ->assertForbidden();
    }

    public function test_biometric_device_encrypts_password_and_hides_secret_from_api(): void
    {
        $res = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->postJson('/api/hr/settings/biometric-devices', [
                'name' => 'HQ BioTime Server',
                'protocol' => 'ZKTECO_BIOTIME',
                'base_url' => 'http://192.168.10.50:8080',
                'username' => 'biotime_admin',
                'password' => 'SuperSecretBioPass',
            ]);

        $res->assertCreated();
        $this->assertArrayNotHasKey('password_encrypted', $res->json('data'));
        $this->assertArrayNotHasKey('api_token_encrypted', $res->json('data'));
        $this->assertDatabaseMissing('hr_biometric_devices', ['password_encrypted' => 'SuperSecretBioPass']);
    }

    public function test_hr_records_are_isolated_across_companies(): void
    {
        HrFoundationSeeder::seedForActiveCompany();
        $empA = Employee::create(['employee_code' => 'EMP-A1', 'name' => 'Company A Staff', 'status' => 'ACTIVE']);

        $companyB = Company::create(['group_id' => $this->group->id, 'name' => 'Beta Corp', 'code' => 'BETA']);
        $this->admin->companies()->attach($companyB);
        app(CompanyContext::class)->set($companyB);
        FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);

        // Accessing Company A's employee under Company B header returns 404
        $this->withHeader('X-Company-ID', (string) $companyB->id)
            ->getJson("/api/hr/employees/{$empA->id}")
            ->assertNotFound();
    }

    public function test_compliance_center_advanced_filters_and_org_chart_endpoints(): void
    {
        HrFoundationSeeder::seedDemoEmployees($this->admin);

        // Dashboard Compliance Center + Workforce Movement
        $dash = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/dashboard')
            ->assertOk();

        $this->assertIsInt($dash->json('data.compliance.score'));
        $this->assertCount(12, $dash->json('data.workforce_movement.months'));
        $this->assertGreaterThan(0, $dash->json('data.summary.active_headcount'));

        // Advanced Directory Filters + 6 Status Counts
        $dir = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/employees?min_salary=150000&gender=FEMALE')
            ->assertOk();

        $this->assertGreaterThanOrEqual(2, count($dir->json('data.data')));
        $this->assertEquals(6, $dir->json('data.counts.total'));

        // Org Chart Tree
        $org = $this->withHeader('X-Company-ID', (string) $this->company->id)
            ->getJson('/api/hr/org-chart')
            ->assertOk();

        $this->assertEquals(6, $org->json('data.total_active'));
        $this->assertNotEmpty($org->json('data.roots'));
    }
}
