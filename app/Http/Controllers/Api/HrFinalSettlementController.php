<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\FinalSettlementService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrExitClearance, HrFinalSettlement};
use App\Services\Pdf\HrFinalSettlementPdfService;
use App\Support\TenantRule;
use Illuminate\Http\{JsonResponse, Request, Response};

class HrFinalSettlementController extends Controller
{
    public function __construct(
        protected FinalSettlementService $service,
        protected HrFinalSettlementPdfService $pdfService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = HrFinalSettlement::with($this->service->defaultRelations())
            ->orderByDesc('last_working_date')
            ->orderByDesc('id');

        if ($request->filled('department_id')) {
            $deptId = $request->integer('department_id');
            $query->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($request->filled('designation_id')) {
            $desigId = $request->integer('designation_id');
            $query->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('exit_type')) {
            $query->where('exit_type', $request->string('exit_type')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->where('settlement_number', 'like', $term)
                    ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', $term)->orWhere('employee_code', 'like', $term));
            });
        }

        $stats = HrFinalSettlement::selectRaw("
            COUNT(*) as total_count,
            COALESCE(SUM(CASE WHEN status = 'INITIATED' THEN 1 ELSE 0 END), 0) as initiated_count,
            COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END), 0) as approved_count,
            COALESCE(SUM(CASE WHEN status = 'PAID' THEN 1 ELSE 0 END), 0) as paid_count,
            COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN net_payable_minor ELSE 0 END), 0) as pending_payout_minor,
            COALESCE(SUM(CASE WHEN status = 'PAID' THEN net_payable_minor ELSE 0 END), 0) as total_paid_minor
        ")->first();

        $settledEmpIds = HrFinalSettlement::whereIn('status', ['INITIATED', 'APPROVED', 'PAID'])
            ->pluck('employee_id')
            ->all();

        $allEmployees = Employee::orderBy('name')
            ->get([
                'id',
                'employee_code',
                'name',
                'department_id',
                'designation_id',
                'designation',
                'status',
                'joining_date',
                'exit_date',
                'base_salary_minor',
                'payment_mode',
            ]);

        return $this->ok([
            'summary' => [
                'total_count' => (int) ($stats->total_count ?? 0),
                'initiated_count' => (int) ($stats->initiated_count ?? 0),
                'approved_count' => (int) ($stats->approved_count ?? 0),
                'paid_count' => (int) ($stats->paid_count ?? 0),
                'pending_payout_minor' => (int) ($stats->pending_payout_minor ?? 0),
                'total_paid_minor' => (int) ($stats->total_paid_minor ?? 0),
            ],
            'all_employees' => $allEmployees,
            'eligible_employees' => $allEmployees->reject(fn (Employee $e) => in_array($e->id, $settledEmpIds, true))->values(),
            'data' => $query->limit(200)->get(),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $this->validateSettlementInput($request, true);
        $employee = Employee::findOrFail($data['employee_id']);
        $existing = ! empty($data['settlement_id']) ? HrFinalSettlement::find($data['settlement_id']) : null;

        return $this->ok($this->service->preview($employee, $data, $existing));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateSettlementInput($request);
        $employee = Employee::findOrFail($data['employee_id']);
        $settlement = $this->service->saveSettlement($employee, $data, $request->user()?->id);

        return $this->ok($settlement, "Exit & Final Settlement {$settlement->settlement_number} initiated for {$employee->name}.", 201);
    }

    public function update(Request $request, HrFinalSettlement $settlement): JsonResponse
    {
        $data = $this->validateSettlementInput($request);
        $employee = Employee::findOrFail($settlement->employee_id);
        $updated = $this->service->saveSettlement($employee, $data, $request->user()?->id, $settlement);

        return $this->ok($updated, "Final Settlement {$updated->settlement_number} updated.");
    }

    public function updateClearance(Request $request, HrExitClearance $clearance): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:PENDING,CLEARED,WAIVED'],
            'asset_deduction' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $settlement = $this->service->updateClearance($clearance, $data, $request->user()?->id);

        return $this->ok($settlement, "Clearance gate {$clearance->department_code} updated to {$data['status']}.");
    }

    public function clearAll(Request $request, HrFinalSettlement $settlement): JsonResponse
    {
        $data = $request->validate([
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->service->clearAllDepartments($settlement, $data['remarks'] ?? null, $request->user()?->id);

        return $this->ok($updated, "All department clearances completed for {$updated->settlement_number}.");
    }

    public function approve(Request $request, HrFinalSettlement $settlement): JsonResponse
    {
        $updated = $this->service->approveSettlement($settlement, (int) $request->user()->id);

        return $this->ok($updated, "Final Settlement {$updated->settlement_number} Finance-approved and posted to General Ledger.");
    }

    public function disburse(Request $request, HrFinalSettlement $settlement): JsonResponse
    {
        $data = $request->validate([
            'paid_bank' => ['nullable', 'numeric', 'min:0'],
            'paid_cash' => ['nullable', 'numeric', 'min:0'],
            'payment_date' => ['required', 'date'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $updated = $this->service->disburseSettlement($settlement, $data, (int) $request->user()->id);

        return $this->ok($updated, "Final Settlement {$updated->settlement_number} disbursed and posted to General Ledger.");
    }

    public function cancel(HrFinalSettlement $settlement): JsonResponse
    {
        $updated = $this->service->cancelSettlement($settlement);

        return $this->ok($updated, "Final Settlement {$updated->settlement_number} cancelled.");
    }

    public function statementPdf(HrFinalSettlement $settlement): Response
    {
        $pdf = $this->pdfService->settlementStatementPdf($settlement);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="final-settlement-'.$settlement->settlement_number.'.pdf"',
        ]);
    }

    public function experienceLetterPdf(HrFinalSettlement $settlement): Response
    {
        $pdf = $this->pdfService->experienceCertificatePdf($settlement);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="experience-certificate-'.$settlement->settlement_number.'.pdf"',
        ]);
    }

    // =========================================================================
    // Employee Self-Service (ESS) Final Settlement & Experience Letter
    // =========================================================================
    public function essSettlement(Request $request): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->first();
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No employee profile linked to your account.'], 404);
        }

        $settlements = HrFinalSettlement::with('clearances.clearer:id,name')
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'CANCELLED')
            ->orderByDesc('id')
            ->get();

        return $this->ok($settlements);
    }

    public function essStatementPdf(Request $request, HrFinalSettlement $settlement): Response
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $settlement->employee_id === (int) $employee->id, 403);

        return $this->statementPdf($settlement);
    }

    public function essExperiencePdf(Request $request, HrFinalSettlement $settlement): Response
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $settlement->employee_id === (int) $employee->id, 403);
        abort_unless(in_array($settlement->status, ['APPROVED', 'PAID'], true), 403, 'Experience certificate is available once Final Settlement is approved.');

        return $this->experienceLetterPdf($settlement);
    }

    protected function validateSettlementInput(Request $request, bool $isPreview = false): array
    {
        return $request->validate([
            'settlement_id' => $isPreview ? ['nullable', 'integer'] : ['prohibited'],
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'exit_type' => ['nullable', 'in:RESIGNATION,TERMINATION,CONTRACT_END,RETIREMENT'],
            'notice_date' => ['nullable', 'date'],
            'last_working_date' => ['required', 'date'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:180'],
            'waive_notice_shortfall' => ['sometimes', 'boolean'],
            'unpaid_salary_days' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'encashable_leave_days' => ['nullable', 'numeric', 'min:0', 'max:365'],
            'gratuity' => ['nullable', 'numeric', 'min:0'],
            'other_earnings' => ['nullable', 'numeric', 'min:0'],
            'loan_recovery' => ['nullable', 'numeric', 'min:0'],
            'tax_deduction' => ['nullable', 'numeric', 'min:0'],
            'other_deductions' => ['nullable', 'numeric', 'min:0'],
            'exit_reason' => ['nullable', 'string', 'max:1500'],
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);
    }

    protected function ok(mixed $data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
