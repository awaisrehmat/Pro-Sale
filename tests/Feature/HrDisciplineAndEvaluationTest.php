<?php

namespace Tests\Feature;

use App\Domain\Payroll\Services\PayrollSessionService;
use App\Models\{
    Company,
    Employee,
    FinancialYear,
    Group,
    HrEmployeeWarning,
    HrPayrollAdjustment,
    HrWarningReason,
    User,
};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HrDisciplineAndEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['hr.view', 'hr.manage', 'hr.discipline', 'hr.settings', 'hr.ess', 'payroll.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());

        $group = Group::create(['name' => 'Discipline Test Group', 'code' => 'DTG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Enterprise Holdings', 'code' => 'ENT']);
        $this->admin = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->admin->assignRole($adminRole);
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

        HrFoundationSeeder::seedForActiveCompany();
        HrFoundationSeeder::seedDemoEmployees($this->admin);

        Sanctum::actingAs($this->admin);
    }

    public function test_progressive_warning_escalation_fine_sync_revocation_termination_and_letter_pdf(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];
        $emp = Employee::where('employee_code', 'EMP-004')->firstOrFail();
        $reason = HrWarningReason::firstOrFail();

        // Ensure an active payroll session exists so the fine links directly to it
        $session = app(PayrollSessionService::class)->create([
            'period_year' => 2026,
            'period_month' => 12,
        ], $this->admin->id);

        // 0 prior active warnings -> recommends FIRST
        $this->withHeaders($headers)
            ->getJson("/api/hr/warnings/escalation-preview/{$emp->id}")
            ->assertOk()
            ->assertJsonPath('data.prior_active_count', 0)
            ->assertJsonPath('data.recommended_level', 'FIRST');

        // 1. Issue First Warning with PKR 2,500 fine -> auto-creates payroll adjustment in active session
        $w1Res = $this->withHeaders($headers)
            ->postJson('/api/hr/warnings', [
                'employee_id' => $emp->id,
                'warning_reason_id' => $reason->id,
                'subject' => 'Unannounced Warehouse Absence',
                'incident_date' => '2026-12-10',
                'issue_date' => '2026-12-11',
                'description' => 'Absent from warehouse shift without prior supervisor approval.',
                'corrective_action' => 'Notify HOD 24 hours prior to leave.',
                'fine' => 2500,
            ])
            ->assertCreated()
            ->assertJsonPath('data.warning_level', 'FIRST')
            ->assertJsonPath('data.fine_minor', 250_000);

        $w1Id = $w1Res->json('data.id');
        $adjId = $w1Res->json('data.payroll_adjustment_id');
        $this->assertNotNull($adjId);

        $adj = HrPayrollAdjustment::findOrFail($adjId);
        $this->assertSame('FINE', $adj->category);
        $this->assertSame('DEDUCTION', $adj->direction);
        $this->assertSame(250_000, $adj->amount_minor);
        $this->assertSame($session->id, $adj->payroll_session_id);
        $this->assertSame('APPROVED', $adj->status);

        // Warning Letter FPDF renders valid PDF binary
        $pdfRes = $this->withHeaders($headers)
            ->get("/api/hr/warnings/{$w1Id}/letter/pdf")
            ->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

        // Revoking W1 cancels unapplied payroll fine and resets active escalation count back to 0!
        $this->withHeaders($headers)
            ->postJson("/api/hr/warnings/{$w1Id}/revoke", ['reason' => 'Medical certificate provided on appeal'])
            ->assertOk()
            ->assertJsonPath('data.status', 'REVOKED');

        $this->assertSame('CANCELLED', $adj->fresh()->status);

        $this->withHeaders($headers)
            ->getJson("/api/hr/warnings/escalation-preview/{$emp->id}")
            ->assertOk()
            ->assertJsonPath('data.prior_active_count', 0)
            ->assertJsonPath('data.recommended_level', 'FIRST');

        // Re-issue FIRST -> SECOND -> FINAL_TERMINATION with terminate_employee = true
        $this->withHeaders($headers)->postJson('/api/hr/warnings', [
            'employee_id' => $emp->id,
            'subject' => 'Stage 1 Notice',
            'issue_date' => '2026-12-12',
            'description' => 'First active warning on record.',
        ])->assertCreated()->assertJsonPath('data.warning_level', 'FIRST');

        $this->withHeaders($headers)->postJson('/api/hr/warnings', [
            'employee_id' => $emp->id,
            'subject' => 'Stage 2 Escalated Notice',
            'issue_date' => '2026-12-15',
            'description' => 'Second active warning on record.',
        ])->assertCreated()->assertJsonPath('data.warning_level', 'SECOND');

        $this->withHeaders($headers)
            ->getJson("/api/hr/warnings/escalation-preview/{$emp->id}")
            ->assertOk()
            ->assertJsonPath('data.prior_active_count', 2)
            ->assertJsonPath('data.recommended_level', 'FINAL_TERMINATION');

        $this->withHeaders($headers)->postJson('/api/hr/warnings', [
            'employee_id' => $emp->id,
            'subject' => 'Final Show-Cause & Termination',
            'issue_date' => '2026-12-20',
            'description' => 'Third violation resulting in disciplinary termination.',
            'terminate_employee' => true,
        ])->assertCreated()->assertJsonPath('data.warning_level', 'FINAL_TERMINATION');

        $emp->refresh();
        $this->assertSame('TERMINATED', $emp->status);
        $this->assertFalse((bool) $emp->is_active);
        $this->assertDatabaseHas('hr_employee_status_logs', [
            'employee_id' => $emp->id,
            'to_status' => 'TERMINATED',
        ]);
    }

    public function test_kpi_template_weight_validation_performance_evaluation_scoring_pdf_and_ess_acknowledgement(): void
    {
        $headers = ['X-Company-Id' => $this->company->id];

        // 1. Reject template whose weights do not sum to 100%
        $this->withHeaders($headers)
            ->postJson('/api/hr/evaluation-templates', [
                'code' => 'TPL-BAD',
                'name' => 'Unbalanced Template',
                'criteria' => [
                    ['category' => 'Delivery', 'title' => 'Output', 'weight' => 50, 'max_score' => 5],
                    ['category' => 'Quality', 'title' => 'Accuracy', 'weight' => 30, 'max_score' => 5],
                ],
            ])
            ->assertStatus(422);

        // 2. Save valid 100% KPI template
        $tplRes = $this->withHeaders($headers)
            ->postJson('/api/hr/evaluation-templates', [
                'code' => 'TPL-ENG',
                'name' => 'Software Engineering KPI Scorecard',
                'criteria' => [
                    ['category' => 'Delivery', 'title' => 'Sprint Delivery', 'weight' => 50, 'max_score' => 5],
                    ['category' => 'Quality', 'title' => 'Code & Test Quality', 'weight' => 30, 'max_score' => 5],
                    ['category' => 'Teamwork', 'title' => 'Peer Reviews & Ownership', 'weight' => 20, 'max_score' => 5],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'TPL-ENG');

        $tplId = $tplRes->json('data.id');
        $emp = Employee::where('employee_code', 'EMP-006')->firstOrFail();

        // Link a dedicated ESS user to EMP-006 to test My HR Portal acknowledgement & cross-tenant/employee guard
        $essRole = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);
        $essRole->syncPermissions([Permission::where(['name' => 'hr.ess', 'guard_name' => 'sanctum'])->firstOrFail()]);
        $essUser = User::factory()->create(['group_id' => $this->company->group_id, 'is_active' => true]);
        $essUser->assignRole($essRole);
        $essUser->companies()->attach($this->company);
        $emp->update(['user_id' => $essUser->id]);

        // 3. Create finalized Performance Evaluation:
        // (4.6/5 * 50 = 46) + (4.5/5 * 30 = 27) + (4.5/5 * 20 = 18) = 91.0% -> OUTSTANDING
        $evalRes = $this->withHeaders($headers)
            ->postJson('/api/hr/evaluations', [
                'employee_id' => $emp->id,
                'template_id' => $tplId,
                'cycle_label' => 'FY 2026-2027 Annual Appraisal',
                'review_type' => 'ANNUAL',
                'period_from' => '2026-07-01',
                'period_to' => '2026-12-20',
                'evaluation_date' => '2026-12-21',
                'recommended_action' => 'PROMOTION',
                'status' => 'FINALIZED',
                'strengths' => 'High ownership and zero defects.',
                'scores' => [
                    ['category' => 'Delivery', 'title' => 'Sprint Delivery', 'weight' => 50, 'max_score' => 5, 'score' => 4.6],
                    ['category' => 'Quality', 'title' => 'Code & Test Quality', 'weight' => 30, 'max_score' => 5, 'score' => 4.5],
                    ['category' => 'Teamwork', 'title' => 'Peer Reviews & Ownership', 'weight' => 20, 'max_score' => 5, 'score' => 4.5],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.grade', 'OUTSTANDING')
            ->assertJsonPath('data.status', 'FINALIZED');

        $this->assertEqualsWithDelta(91.0, (float) $evalRes->json('data.overall_score_percent'), 0.05);
        $evalId = $evalRes->json('data.id');

        // Also issue a First Warning to EMP-006 so ESS can acknowledge both
        $warnRes = $this->withHeaders($headers)->postJson('/api/hr/warnings', [
            'employee_id' => $emp->id,
            'subject' => 'Late Timesheet Submission',
            'issue_date' => '2026-12-21',
            'description' => 'Monthly timesheet submitted 2 days after cutoff.',
        ])->assertCreated();
        $warnId = $warnRes->json('data.id');

        // 4. Appraisal Report FPDF renders valid PDF binary
        $pdfRes = $this->withHeaders($headers)
            ->get("/api/hr/evaluations/{$evalId}/report/pdf")
            ->assertOk();
        $this->assertStringStartsWith('%PDF-1.', $pdfRes->getContent());

        // 5. Switch to ESS user -> inspect /api/hr/me/discipline, acknowledge both, and verify 403 on another employee's warning
        Sanctum::actingAs($essUser);

        $this->withHeaders($headers)
            ->getJson('/api/hr/me/discipline')
            ->assertOk()
            ->assertJsonCount(1, 'data.evaluations')
            ->assertJsonCount(1, 'data.warnings');

        $this->withHeaders($headers)
            ->postJson("/api/hr/me/evaluations/{$evalId}/acknowledge", [
                'employee_comments' => 'Reviewed with my manager and aligned on Q3 goals.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'ACKNOWLEDGED');

        $this->withHeaders($headers)
            ->postJson("/api/hr/me/warnings/{$warnId}/acknowledge", [
                'employee_response' => 'Noted, will submit timesheets before the 25th each month.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'ACKNOWLEDGED');

        $otherWarning = HrEmployeeWarning::where('employee_id', '!=', $emp->id)->firstOrFail();
        $this->withHeaders($headers)
            ->postJson("/api/hr/me/warnings/{$otherWarning->id}/acknowledge")
            ->assertForbidden();
    }
}
