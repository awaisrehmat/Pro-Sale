<?php

namespace App\Http\Controllers\Api;

use App\Domain\Procurement\Services\ProcurementReportService;
use App\Http\Controllers\Controller;
use App\Models\{HrDepartment, Product, ProductCategory, Supplier};
use Illuminate\Http\{JsonResponse, Request, Response};

class ProcurementReportController extends Controller
{
    public function __construct(
        private readonly ProcurementReportService $reports,
    ) {}

    public function meta(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'catalog' => $this->reports->catalog(),
                'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
                'departments' => HrDepartment::orderBy('name')->get(['id', 'code', 'name']),
                'products' => Product::where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name']),
                'categories' => ProductCategory::orderBy('name')->get(['id', 'name']),
            ],
        ]);
    }

    public function show(Request $request, string $reportKey): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => $this->reports->generate($reportKey, $request->query()),
        ]);
    }

    public function exportCsv(Request $request, string $reportKey): Response
    {
        $payload = $this->reports->generate($reportKey, $request->query());
        $csv = $this->reports->toCsv($payload);
        $filename = 'procurement-'.$reportKey.'-'.now()->format('Y-m-d').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
