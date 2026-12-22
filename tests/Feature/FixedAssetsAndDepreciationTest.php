<?php

namespace Tests\Feature;

use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Models\{Company, FinancialYear, FixedAsset, Supplier, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, DatabaseSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FixedAssetsAndDepreciationTest extends TestCase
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
        $this->company = Company::firstOrFail();
        app(CompanyContext::class)->set($this->company);

        $this->fy = FinancialYear::where('company_id', $this->company->id)->where('status', 'active')->firstOrFail();
        app(FinancialYearContext::class)->set($this->fy);
        ChartOfAccountsSeeder::seedForActiveCompany();

        Sanctum::actingAs($this->admin);
    }

    private function headers(): array
    {
        return [
            'X-Company-Id' => (string) $this->company->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ];
    }

    public function test_fixed_asset_capitalization_slm_wdv_depreciation_reversal_disposal_gain_loss_pdf_and_gl_health(): void
    {
        $date = $this->fy->start_date->toDateString();
        $year = (int) $this->fy->start_date->format('Y');
        $month = (int) $this->fy->start_date->format('m');

        $supplier = Supplier::create(['name' => 'Atlas Motors Ltd', 'phone' => '0300-7788990', 'is_active' => true]);

        // 1. Capitalize SLM Asset via Bank Transfer: Cost 120,000, Salvage 0, Life 60 mos => 2,000/month
        $slmRes = $this->withHeaders($this->headers())->postJson('/api/gl/fixed-assets', [
            'name' => 'Dell PowerEdge Rack Server',
            'category' => 'IT_EQUIPMENT',
            'serial_number' => 'DL-SRV-009',
            'acquisition_date' => $date,
            'in_service_date' => $date,
            'funding_source' => 'bank_transfer',
            'acquisition_cost' => 120000,
            'salvage_value' => 0,
            'useful_life_months' => 60,
            'depreciation_method' => 'STRAIGHT_LINE',
            'annual_rate_percent' => 20,
        ])->assertCreated();
        $slmId = $slmRes->json('data.id');
        $this->assertNotNull($slmRes->json('data.acquisition_gl_transaction_id'));

        // 2. Capitalize WDV Asset on Vendor Credit (AP): Cost 240,000, Salvage 20,000, WDV 20%/yr => 240,000 * 0.20 / 12 = 4,000/month
        $wdvRes = $this->withHeaders($this->headers())->postJson('/api/gl/fixed-assets', [
            'name' => 'Delivery Van Suzuki Bolan',
            'category' => 'VEHICLES',
            'supplier_id' => $supplier->id,
            'acquisition_date' => $date,
            'in_service_date' => $date,
            'funding_source' => 'vendor_credit',
            'acquisition_cost' => 240000,
            'salvage_value' => 20000,
            'useful_life_months' => 60,
            'depreciation_method' => 'DECLINING_BALANCE',
            'annual_rate_percent' => 20,
        ])->assertCreated();
        $wdvId = $wdvRes->json('data.id');

        // 3. Preview & Run Monthly Depreciation -> Expected: 2,000 + 4,000 = 6,000 PKR (600,000 minor)
        $prev = $this->withHeaders($this->headers())
            ->getJson("/api/gl/fixed-assets/depreciation/preview?period_year={$year}&period_month={$month}")
            ->assertOk();
        $this->assertSame(2, $prev->json('data.assets_count'));
        $this->assertSame(600_000, $prev->json('data.total_depreciation_minor'));

        $runRes = $this->withHeaders($this->headers())->postJson('/api/gl/fixed-assets/depreciation/run', [
            'period_year' => $year,
            'period_month' => $month,
            'posting_date' => $date,
        ])->assertCreated();
        $runId = $runRes->json('data.id');
        $this->assertNotNull($runRes->json('data.gl_transaction_id'));
        $this->assertSame(600_000, $runRes->json('data.total_depreciation_minor'));

        // Duplicate depreciation in same month must be rejected (422)
        $this->withHeaders($this->headers())->postJson('/api/gl/fixed-assets/depreciation/run', [
            'period_year' => $year,
            'period_month' => $month,
            'posting_date' => $date,
        ])->assertStatus(422);

        $slm = FixedAsset::findOrFail($slmId);
        $wdv = FixedAsset::findOrFail($wdvId);
        $this->assertSame(200_000, $slm->accumulated_depreciation_minor);
        $this->assertSame(11_800_000, $slm->net_book_value_minor);
        $this->assertSame(400_000, $wdv->accumulated_depreciation_minor);
        $this->assertSame(23_600_000, $wdv->net_book_value_minor);

        // 4. Reverse depreciation run -> restores exact NBV, then re-post cleanly
        $this->withHeaders($this->headers())->postJson("/api/gl/fixed-assets/depreciation/{$runId}/reverse", [
            'reason' => 'Audit adjustment test',
        ])->assertOk();
        $this->assertSame(12_000_000, $slm->fresh()->net_book_value_minor);

        $this->withHeaders($this->headers())->postJson('/api/gl/fixed-assets/depreciation/run', [
            'period_year' => $year,
            'period_month' => $month,
            'posting_date' => $date,
        ])->assertCreated();

        // 5. Dispose SLM Asset at a GAIN (NBV = 118,000, Sold for 130,000 => Gain +12,000)
        $dispGain = $this->withHeaders($this->headers())->postJson("/api/gl/fixed-assets/{$slmId}/dispose", [
            'disposal_type' => 'SOLD',
            'disposal_date' => $date,
            'sale_proceeds' => 130000,
            'payment_method' => 'bank_transfer',
            'disposal_notes' => 'Sold to IT partner',
        ])->assertOk();
        $this->assertSame('DISPOSED', $dispGain->json('data.status'));
        $this->assertSame(1_200_000, $dispGain->json('data.disposal_gain_loss_minor'));

        // 6. Scrap WDV Asset at a LOSS (NBV = 236,000, Proceeds 0 => Loss -236,000)
        $dispLoss = $this->withHeaders($this->headers())->postJson("/api/gl/fixed-assets/{$wdvId}/dispose", [
            'disposal_type' => 'SCRAPPED',
            'disposal_date' => $date,
            'disposal_notes' => 'Written off after accident',
        ])->assertOk();
        $this->assertSame('DISPOSED', $dispLoss->json('data.status'));
        $this->assertSame(-23_600_000, $dispLoss->json('data.disposal_gain_loss_minor'));

        // 7. Register PDF + Overview
        $pdf = $this->withHeaders($this->headers())->get('/api/gl/fixed-assets/register/pdf')->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $this->withHeaders($this->headers())->getJson('/api/gl/fixed-assets/overview')->assertOk();

        // 8. Immutable GL MUST be 100% HEALTHY with 0 zero-sum delta & intact SHA-256 hash chain!
        $report = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($report['healthy']);
        $this->assertEquals(0, $report['zero_sum']['delta_minor']);
        $this->assertTrue($report['hash_chain']['is_valid']);
    }
}
