<?php

namespace Tests\Feature;

use App\Models\{Company, FinancialYear, SystemActivityLog, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ComprehensiveAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->admin->update(['password' => Hash::make('SecretPass!123')]);
        $this->company = Company::firstOrFail();
        app(CompanyContext::class)->set($this->company);

        $this->fy = FinancialYear::where('company_id', $this->company->id)->where('status', 'active')->firstOrFail();
        app(FinancialYearContext::class)->set($this->fy);
    }

    public function test_every_action_across_auth_hrms_procurement_sales_and_exports_is_audited_and_immutable(): void
    {
        // 1. Failed login is logged with zero password leakage
        $this->postJson('/api/login', [
            'email' => $this->admin->email,
            'password' => 'WrongPassword999',
        ])->assertStatus(422);

        $failedLog = SystemActivityLog::withoutGlobalScopes()->where('action', 'LOGIN_FAILED')->latest('id')->first();
        $this->assertNotNull($failedLog);
        $this->assertSame('AUTH', $failedLog->module);
        $this->assertStringNotContainsString('WrongPassword999', json_encode($failedLog->metadata));

        // 2. Successful login creates exactly ONE LOGIN_SUCCESS entry (no middleware duplicate)
        $loginRes = $this->postJson('/api/login', [
            'email' => $this->admin->email,
            'password' => 'SecretPass!123',
        ])->assertOk();
        $token = $loginRes->json('data.token');

        $this->assertSame(
            1,
            SystemActivityLog::withoutGlobalScopes()->where('action', 'LOGIN_SUCCESS')->where('user_id', $this->admin->id)->count()
        );

        $headers = [
            'Authorization' => 'Bearer '.$token,
            'X-Company-Id' => (string) $this->company->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ];

        // 3. HRMS write action (Create Employee) -> auto-audited under HRMS
        $empRes = $this->withHeaders($headers)->postJson('/api/employees', [
            'employee_code' => 'AUD-001',
            'name' => 'Audit Staff',
            'base_salary' => 75000,
        ])->assertCreated();
        $this->assertNotNull($empRes->json('data.id'));

        $empAudit = SystemActivityLog::withoutGlobalScopes()
            ->where('module', 'HRMS')
            ->where('subject_label', 'AUD-001')
            ->first();
        $this->assertNotNull($empAudit);
        $this->assertSame('CREATE_EMPLOYEE', $empAudit->action);
        $this->assertSame($this->admin->id, $empAudit->user_id);
        $this->assertSame('POST', $empAudit->metadata['method']);

        // 4. PROCUREMENT write action (Create Supplier) -> auto-audited under PROCUREMENT
        $this->withHeaders($headers)->postJson('/api/suppliers', [
            'name' => 'Audited Vendor Ltd',
            'phone' => '0300-5555555',
        ])->assertCreated();

        $this->assertTrue(
            SystemActivityLog::withoutGlobalScopes()
                ->where('module', 'PROCUREMENT')
                ->where('subject_label', 'Audited Vendor Ltd')
                ->exists()
        );

        // 5. SALES write action (Create Customer) + Failed validation attempt (422) -> both audited!
        $this->withHeaders($headers)->postJson('/api/customers', [
            'name' => 'Audited Buyer Corp',
            'phone' => '0300-4444444',
        ])->assertCreated();

        $this->withHeaders($headers)->postJson('/api/customers', [])->assertStatus(422);

        $this->assertTrue(
            SystemActivityLog::withoutGlobalScopes()
                ->where('module', 'SALES')
                ->where('subject_label', 'Audited Buyer Corp')
                ->exists()
        );
        $failedCreate = SystemActivityLog::withoutGlobalScopes()
            ->where('module', 'SALES')
            ->where('action', 'FAILED_CREATE_CUSTOMER')
            ->first();
        $this->assertNotNull($failedCreate);
        $this->assertSame('FAILED', $failedCreate->metadata['outcome']);
        $this->assertSame(422, $failedCreate->metadata['status_code']);

        // 6. Export CSV is audited as EXPORT_CSV
        $this->withHeaders($headers)->get('/api/activity-logs/csv')->assertOk();
        $this->assertTrue(
            SystemActivityLog::withoutGlobalScopes()
                ->where('action', 'EXPORT_CSV')
                ->exists()
        );

        // 7. Activity Logs API supports outcome=FAILED filter & returns metadata
        $failedFeed = $this->withHeaders($headers)->getJson('/api/activity-logs?outcome=FAILED')->assertOk();
        $this->assertGreaterThanOrEqual(2, $failedFeed->json('data.summary.failed_events'));

        // 8. Logout is audited
        $this->withHeaders($headers)->postJson('/api/logout')->assertOk();
        $this->assertTrue(
            SystemActivityLog::withoutGlobalScopes()->where('action', 'LOGOUT')->where('user_id', $this->admin->id)->exists()
        );

        // 9. Immutability: SystemActivityLog cannot be updated or deleted
        $this->expectException(\LogicException::class);
        $empAudit->update(['description' => 'Tampered']);
    }
}
