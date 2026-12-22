<?php

namespace Tests\Feature;

use App\Models\{Company, Employee, FinancialYear, Group, HrDepartment, HrDesignation, HrJobOpening, HrLocation, HrSalaryRevision, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrRecruitmentTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.settings'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $role = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $role->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Talent Group', 'code' => 'TG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Talent Corp', 'code' => 'TALCO']);
        $this->admin = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->companies()->attach($this->company);
        $this->admin->assignRole($role);

        app(CompanyContext::class)->set($this->company);
        $fy = FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
        app(FinancialYearContext::class)->set($fy);

        HrFoundationSeeder::seedForActiveCompany();
        Sanctum::actingAs($this->admin);
    }

    public function test_full_recruitment_lifecycle_three_rounds_offer_pdf_and_one_click_hire_onboarding(): void
    {
        $dept = HrDepartment::firstOrFail();
        $desig = HrDesignation::firstOrFail();
        $loc = HrLocation::firstOrFail();

        $headers = ['X-Company-ID' => (string) $this->company->id];

        // 1. Post Job Opening with 1 vacancy
        $jobRes = $this->withHeaders($headers)->postJson('/api/hr/recruitment/jobs', [
            'title' => 'Senior Financial Analyst',
            'department_id' => $dept->id,
            'designation_id' => $desig->id,
            'location_id' => $loc->id,
            'employment_type' => 'PERMANENT',
            'vacancies' => 1,
            'min_experience_years' => 3,
            'education_required' => 'ACCA / MBA Finance',
            'salary_min' => 120000,
            'salary_max' => 180000,
            'posting_date' => '2026-12-01',
            'closing_date' => '2026-12-31',
        ])->assertCreated();
        $jobId = $jobRes->json('data.id');
        $this->assertSame('OPEN', $jobRes->json('data.status'));

        // 2. Add Candidate Application
        $candRes = $this->withHeaders($headers)->postJson('/api/hr/recruitment/candidates', [
            'job_opening_id' => $jobId,
            'name' => 'Hina Siddiqui',
            'email' => 'hina.siddiqui@example.com',
            'phone' => '0300-8899776',
            'cnic' => '35202-4455667-8',
            'source' => 'LINKEDIN',
            'qualification' => 'ACCA Affiliate',
            'experience_years' => 4.5,
            'expected_salary' => 155000,
            'rating' => 4,
        ])->assertCreated();
        $candId = $candRes->json('data.id');
        $this->assertSame('APPLIED', $candRes->json('data.stage'));

        // 3. Round 1 (HR) & Round 2 (Technical) Interviews -> auto-advances to INTERVIEWING & updates average rating
        $this->withHeaders($headers)->postJson("/api/hr/recruitment/candidates/{$candId}/interviews", [
            'round_number' => 1,
            'scheduled_at' => '2026-12-10 11:00:00',
            'mode' => 'VIDEO',
            'status' => 'PASSED',
            'rating' => 5,
            'technical_score' => 9,
            'communication_score' => 9,
            'culture_score' => 9,
            'feedback' => 'Strong IFRS background and clear communication.',
        ])->assertOk();

        $this->withHeaders($headers)->postJson("/api/hr/recruitment/candidates/{$candId}/interviews", [
            'round_number' => 2,
            'scheduled_at' => '2026-12-14 15:00:00',
            'mode' => 'ONSITE',
            'status' => 'PASSED',
            'rating' => 5,
            'technical_score' => 10,
            'communication_score' => 9,
            'culture_score' => 10,
            'feedback' => 'Cleared financial modeling case study with top marks.',
        ])->assertOk();

        // 4. Issue Formal Job Offer & Download Official FPDF Offer Letter
        $offerRes = $this->withHeaders($headers)->postJson("/api/hr/recruitment/candidates/{$candId}/offer", [
            'offered_salary' => 160000,
            'offered_stipend' => 10000,
            'offered_joining_date' => '2027-01-01',
            'offer_expiry_date' => '2026-12-28',
            'offer_notes' => 'Includes annual bonus eligibility.',
        ])->assertOk();
        $this->assertSame('OFFERED', $offerRes->json('data.stage'));
        $this->assertSame(160_000_00, $offerRes->json('data.offered_salary_minor'));

        $pdf = $this->withHeaders($headers)->get("/api/hr/recruitment/candidates/{$candId}/offer/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        // 5. One-Click Hire & Onboard -> Creates live Employee, Initial Salary Revision, and auto-marks Job FILLED!
        $hireRes = $this->withHeaders($headers)->postJson("/api/hr/recruitment/candidates/{$candId}/hire", [
            'joining_date' => '2027-01-01',
            'employment_status' => 'PROBATION',
            'payment_mode' => 'BANK',
        ])->assertCreated();

        $empId = $hireRes->json('data.employee.id');
        $this->assertNotNull($empId);
        $this->assertSame('HIRED', $hireRes->json('data.candidate.stage'));
        $this->assertSame($empId, $hireRes->json('data.candidate.hired_employee_id'));

        $employee = Employee::findOrFail($empId);
        $this->assertSame('Hina Siddiqui', $employee->name);
        $this->assertSame(160_000_00, $employee->base_salary_minor);
        $this->assertSame(10_000_00, $employee->stipend_minor);
        $this->assertSame('PROBATION', $employee->status);

        $this->assertTrue(HrSalaryRevision::where('employee_id', $empId)->where('revision_type', 'INITIAL')->exists());

        // Job filled_count incremented to 1/1 -> auto-status FILLED!
        $job = HrJobOpening::findOrFail($jobId);
        $this->assertSame(1, $job->filled_count);
        $this->assertSame('FILLED', $job->status);

        // Overview returns complete KPIs
        $ov = $this->withHeaders($headers)->getJson('/api/hr/recruitment/overview')->assertOk();
        $this->assertSame(1, $ov->json('data.summary.hired_count'));
        $this->assertSame(0, $ov->json('data.summary.open_vacancies'));
    }
}
