<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\FixedAssetService;
use App\Http\Controllers\Controller;
use App\Models\{FixedAsset, FixedAssetDepreciationRun};
use App\Services\Pdf\FixedAssetPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class FixedAssetController extends Controller
{
    public function __construct(
        private readonly FixedAssetService $service,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $data = $this->service->overview($request->only([
            'category',
            'status',
            'method',
            'department_id',
            'search',
        ]));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function show(FixedAsset $fixedAsset): JsonResponse
    {
        $fixedAsset->load([
            'department:id,code,name',
            'location:id,name',
            'custodian:id,employee_code,name',
            'supplier:id,name',
            'acquisitionGlTransaction:id,journal_number',
            'disposalGlTransaction:id,journal_number',
            'depreciationLines.run:id,run_number,posting_date',
        ]);

        return response()->json(['success' => true, 'data' => $fixedAsset]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'asset_code' => ['nullable', 'string', 'max:40', TenantRule::unique('fixed_assets', 'asset_code')],
            'name' => ['required', 'string', 'max:160'],
            'category' => ['required', 'in:IT_EQUIPMENT,VEHICLES,FURNITURE,MACHINERY,BUILDINGS,OFFICE_EQUIPMENT,OTHER'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'custodian_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'supplier_id' => ['nullable', 'integer', TenantRule::exists('suppliers')],
            'acquisition_date' => ['required', 'date', FinancialYearRule::date()],
            'in_service_date' => ['nullable', 'date'],
            'funding_source' => ['required', 'in:bank_transfer,cash,card,vendor_credit,opening_balance'],
            'acquisition_cost' => ['required', 'numeric', 'gt:0'],
            'salvage_value' => ['nullable', 'numeric', 'min:0'],
            'opening_accumulated_depreciation' => ['nullable', 'numeric', 'min:0'],
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:600'],
            'depreciation_method' => ['required', 'in:STRAIGHT_LINE,DECLINING_BALANCE'],
            'annual_rate_percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $asset = $this->service->registerAsset($data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Fixed asset {$asset->asset_code} ({$asset->name}) capitalized and posted to GL.",
            'data' => $asset,
        ], 201);
    }

    public function previewDepreciation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $preview = $this->service->previewMonthlyDepreciation((int) $data['period_year'], (int) $data['period_month']);

        return response()->json(['success' => true, 'data' => $preview]);
    }

    public function runDepreciation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'posting_date' => ['required', 'date', FinancialYearRule::date()],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $run = $this->service->runMonthlyDepreciation(
            (int) $data['period_year'],
            (int) $data['period_month'],
            $data['posting_date'],
            $request->user()->id,
            $data['notes'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => "Depreciation run {$run->run_number} posted for {$run->assets_count} asset(s) to GL.",
            'data' => $run,
        ], 201);
    }

    public function reverseDepreciation(Request $request, FixedAssetDepreciationRun $run): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $reversed = $this->service->reverseDepreciationRun($run, $data['reason'], $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Depreciation run {$reversed->run_number} reversed and GL entry mirrored.",
            'data' => $reversed,
        ]);
    }

    public function dispose(Request $request, FixedAsset $fixedAsset): JsonResponse
    {
        $data = $request->validate([
            'disposal_type' => ['required', 'in:SOLD,SCRAPPED,WRITTEN_OFF,LOST_DAMAGED'],
            'disposal_date' => ['required', 'date', FinancialYearRule::date()],
            'sale_proceeds' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:bank_transfer,cash,card,other'],
            'disposal_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $disposed = $this->service->disposeAsset($fixedAsset, $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Asset {$disposed->asset_code} retired ({$disposed->disposal_type}) and Gain/Loss posted to GL.",
            'data' => $disposed,
        ]);
    }

    public function registerPdf(FixedAssetPdfService $pdf): Response
    {
        $bytes = $pdf->registerPdf();

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="fixed-asset-register-'.now()->format('Y-m-d').'.pdf"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
