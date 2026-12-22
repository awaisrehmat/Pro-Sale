<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\HrReportService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrDepartment, HrDesignation, HrLeaveType, HrLocation, PayrollRun};
use Illuminate\Http\{JsonResponse, Request, Response};

class HrReportController extends Controller
{
    public function __construct(protected HrReportService $reports) {}

    public function meta(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'catalog' => $this->reports->catalog(),
                'departments' => HrDepartment::orderBy('name')->get(['id', 'code', 'name']),
                'designations' => HrDesignation::orderBy('title')->get(['id', 'title', 'department_id']),
                'locations' => HrLocation::orderBy('name')->get(['id', 'code', 'name']),
                'leave_types' => HrLeaveType::orderBy('code')->get(['id', 'code', 'name']),
                'employees' => Employee::orderBy('name')->get(['id', 'employee_code', 'name', 'department_id', 'designation_id', 'location_id', 'status']),
                'payroll_runs' => PayrollRun::where('status', '!=', 'REVERSED')
                    ->orderByDesc('period_year')
                    ->orderByDesc('period_month')
                    ->orderByDesc('id')
                    ->limit(36)
                    ->get(['id', 'run_number', 'period_year', 'period_month', 'stage', 'status']),
            ],
        ]);
    }

    public function show(Request $request, string $reportKey): JsonResponse
    {
        $payload = $this->reports->generate($reportKey, $request->query());

        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => $payload,
        ]);
    }

    public function exportCsv(Request $request, string $reportKey): Response
    {
        $payload = $this->reports->generate($reportKey, $request->query());
        $csv = $this->reports->toCsv($payload);
        $filename = $reportKey.'-'.now()->format('Y-m-d').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function consolidated(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->group_id && $user->is_group_admin, 403, 'Group administrator access is required for consolidated HR reports.');

        $year = $request->filled('year') ? $request->integer('year') : null;
        $month = $request->filled('month') ? $request->integer('month') : null;

        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => $this->reports->consolidatedGroupRollup((int) $user->group_id, $year, $month),
        ]);
    }
}
