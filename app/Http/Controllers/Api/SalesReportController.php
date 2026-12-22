<?php

namespace App\Http\Controllers\Api;

use App\Domain\Sales\Services\SalesReportService;
use App\Http\Controllers\Controller;
use App\Models\{Customer, Employee, Product};
use Illuminate\Http\{JsonResponse, Request, Response};

class SalesReportController extends Controller
{
    public function __construct(
        private readonly SalesReportService $reports,
    ) {}

    public function meta(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'catalog' => $this->reports->catalog(),
                'customers' => Customer::orderBy('name')->get(['id', 'name']),
                'salespeople' => Employee::orderBy('name')->get(['id', 'employee_code', 'name']),
                'products' => Product::where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name']),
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
        $filename = 'sales-'.$reportKey.'-'.now()->format('Y-m-d').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
