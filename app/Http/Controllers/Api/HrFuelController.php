<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\FuelManagementService;
use App\Domain\Payroll\Services\PayrollSessionService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrFuelAllowance, HrFuelBill, HrFuelRate};
use App\Services\Pdf\HrFuelPdfService;
use App\Support\TenantRule;
use Illuminate\Http\{JsonResponse, Request, Response};

class HrFuelController extends Controller
{
    public function __construct(
        protected FuelManagementService $service,
        protected HrFuelPdfService $pdfService,
        protected PayrollSessionService $sessions,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $rate = $this->service->currentRate();
        $activeSession = $this->sessions->ensureActive($request->user()?->id);

        // Allowances query
        $alQ = HrFuelAllowance::with([
            'employee:id,employee_code,name,department_id,designation_id,designation,base_salary_minor,status',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'approver:id,name',
        ])->orderByDesc('id');

        if ($request->filled('department_id')) {
            $deptId = $request->integer('department_id');
            $alQ->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($request->filled('designation_id')) {
            $desigId = $request->integer('designation_id');
            $alQ->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($request->filled('employee_id')) {
            $alQ->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('fuel_type')) {
            $alQ->where('fuel_type', $request->string('fuel_type')->toString());
        }
        if ($request->filled('status')) {
            $alQ->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $alQ->where(function ($sub) use ($term) {
                $sub->where('vehicle_number', 'like', $term)
                    ->orWhere('fuel_card_number', 'like', $term)
                    ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', $term)->orWhere('employee_code', 'like', $term));
            });
        }

        // Compute session/month bill usage per employee for live quota progress
        $usageQ = HrFuelBill::where('status', '!=', 'REJECTED');
        if ($activeSession) {
            $usageQ->where('payroll_session_id', $activeSession->id);
        } else {
            $usageQ->whereYear('bill_date', now()->year)->whereMonth('bill_date', now()->month);
        }
        $usageByEmp = $usageQ->selectRaw('employee_id, COALESCE(SUM(total_liters), 0) as used_liters, COALESCE(SUM(total_amount_minor), 0) as used_amount_minor')
            ->groupBy('employee_id')
            ->get()
            ->keyBy('employee_id');

        $allowances = $alQ->get()->map(function (HrFuelAllowance $al) use ($rate, $usageByEmp) {
            $rateMinor = $rate->rateMinorFor($al->fuel_type);
            $monthlyValueMinor = (int) round($al->monthly_liters * $rateMinor);
            $usage = $usageByEmp->get($al->employee_id);
            $usedLiters = round((float) ($usage->used_liters ?? 0), 2);

            return [
                ...$al->toArray(),
                'current_rate_minor' => $rateMinor,
                'monthly_value_minor' => $monthlyValueMinor,
                'used_liters' => $usedLiters,
                'remaining_liters' => round(max(0.0, (float) $al->monthly_liters - $usedLiters), 2),
            ];
        })->values();

        // Bills query
        $billQ = HrFuelBill::with($this->service->billRelations())
            ->orderByDesc('bill_date')
            ->orderByDesc('id');

        if ($request->filled('department_id')) {
            $deptId = $request->integer('department_id');
            $billQ->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($request->filled('designation_id')) {
            $desigId = $request->integer('designation_id');
            $billQ->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($request->filled('employee_id')) {
            $billQ->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('fuel_type')) {
            $billQ->where('fuel_type', $request->string('fuel_type')->toString());
        }
        if ($request->filled('bill_status')) {
            $billQ->where('status', $request->string('bill_status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $billQ->where(function ($sub) use ($term) {
                $sub->where('bill_number', 'like', $term)
                    ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', $term)->orWhere('employee_code', 'like', $term));
            });
        }
        $bills = $billQ->limit(250)->get();

        // Executive KPIs
        $allApproved = HrFuelAllowance::where('status', 'APPROVED')->get();
        $totalAllowedLiters = round((float) $allApproved->sum('monthly_liters'), 2);
        $totalMonthlyValueMinor = (int) $allApproved->sum(fn (HrFuelAllowance $a) => (int) round($a->monthly_liters * $rate->rateMinorFor($a->fuel_type)));

        $billStats = HrFuelBill::selectRaw("
            COUNT(*) as total_bills,
            COALESCE(SUM(CASE WHEN status != 'REJECTED' THEN total_liters ELSE 0 END), 0) as total_billed_liters,
            COALESCE(SUM(CASE WHEN status != 'REJECTED' THEN total_amount_minor ELSE 0 END), 0) as total_billed_minor,
            COALESCE(SUM(CASE WHEN status IN ('PENDING', 'APPROVED') THEN total_amount_minor ELSE 0 END), 0) as pending_claims_minor,
            COALESCE(SUM(CASE WHEN status IN ('PENDING', 'APPROVED') THEN 1 ELSE 0 END), 0) as pending_claims_count
        ")->first();

        return $this->ok([
            'current_rate' => $rate->load('updater:id,name'),
            'rate_history' => HrFuelRate::with('updater:id,name')->orderByDesc('effective_date')->orderByDesc('id')->limit(25)->get(),
            'active_session' => $activeSession,
            'summary' => [
                'entitled_staff_count' => $allApproved->count(),
                'total_allowed_liters' => $totalAllowedLiters,
                'monthly_liability_minor' => $totalMonthlyValueMinor,
                'total_bills_count' => (int) ($billStats->total_bills ?? 0),
                'total_billed_liters' => round((float) ($billStats->total_billed_liters ?? 0), 2),
                'total_billed_minor' => (int) ($billStats->total_billed_minor ?? 0),
                'pending_claims_count' => (int) ($billStats->pending_claims_count ?? 0),
                'pending_claims_minor' => (int) ($billStats->pending_claims_minor ?? 0),
            ],
            'allowances' => $allowances,
            'bills' => $bills,
        ]);
    }

    public function updateRates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'petrol_rate' => ['required', 'numeric', 'gt:0'],
            'diesel_rate' => ['required', 'numeric', 'gt:0'],
            'hobc_rate' => ['required', 'numeric', 'gt:0'],
            'effective_date' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $rate = $this->service->updateRates($data, $request->user()?->id);

        return $this->ok($rate, 'Market fuel rates updated successfully.', 201);
    }

    public function storeAllowance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer', TenantRule::exists('employees')],
            'fuel_type' => ['required', 'in:PETROL,DIESEL,HOBC'],
            'monthly_liters' => ['required', 'numeric', 'min:0', 'max:2000'],
            'settlement_mode' => ['nullable', 'in:PAYROLL_ALLOWANCE,BILL_REIMBURSEMENT,HYBRID'],
            'vehicle_number' => ['nullable', 'string', 'max:40'],
            'vehicle_model' => ['nullable', 'string', 'max:80'],
            'fuel_card_number' => ['nullable', 'string', 'max:60'],
            'effective_date' => ['nullable', 'date'],
            'status' => ['nullable', 'in:PENDING,APPROVED,SUSPENDED'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! empty($data['employee_ids'])) {
            $count = $this->service->bulkAssignAllowances($data['employee_ids'], $data, $request->user()?->id);

            return $this->ok(['assigned_count' => $count], "Fuel entitlement assigned to {$count} employee(s).", 201);
        }

        if (empty($data['employee_id'])) {
            return response()->json(['success' => false, 'message' => 'Select at least one employee.'], 422);
        }

        $employee = Employee::findOrFail($data['employee_id']);
        $allowance = $this->service->saveAllowance($employee, $data, $request->user()?->id);

        return $this->ok($allowance, "Fuel entitlement saved for {$employee->name}.", 201);
    }

    public function updateAllowanceStatus(Request $request, HrFuelAllowance $allowance): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:PENDING,APPROVED,SUSPENDED'],
        ]);

        $updated = $this->service->setAllowanceStatus($allowance, $data['status'], $request->user()?->id);

        return $this->ok($updated, "Fuel allowance status updated to {$updated->status}.");
    }

    public function syncPayroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payroll_session_id' => ['nullable', 'integer', TenantRule::exists('payroll_sessions')],
        ]);

        $res = $this->service->syncAllowancesToPayrollSession(
            ! empty($data['payroll_session_id']) ? (int) $data['payroll_session_id'] : null,
            $request->user()?->id
        );

        return $this->ok($res, "Synced {$res['synced_count']} monthly fuel allowance(s) into session {$res['session_code']}.");
    }

    public function employeeQuota(Employee $employee): JsonResponse
    {
        return $this->ok($this->service->employeeQuotaSummary($employee));
    }

    public function storeBill(Request $request): JsonResponse
    {
        $data = $this->validateBillInput($request, true);
        $employee = Employee::findOrFail($data['employee_id']);
        $bill = $this->service->submitBill($employee, $data, $request->user()?->id);

        return $this->ok($bill, "Fuel bill {$bill->bill_number} recorded ({$bill->total_liters}L).", 201);
    }

    public function approveBill(Request $request, HrFuelBill $bill): JsonResponse
    {
        $updated = $this->service->approveBill($bill, (int) $request->user()->id);

        return $this->ok($updated, "Fuel bill {$updated->bill_number} approved.");
    }

    public function rejectBill(Request $request, HrFuelBill $bill): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $updated = $this->service->rejectBill($bill, $data['reason']);

        return $this->ok($updated, "Fuel bill {$updated->bill_number} rejected.");
    }

    public function settleBill(Request $request, HrFuelBill $bill): JsonResponse
    {
        $data = $request->validate([
            'payout_channel' => ['required', 'in:PAYROLL,BANK,CASH'],
            'payment_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        $updated = $this->service->settleBill(
            $bill,
            $data['payout_channel'],
            $data['payment_date'],
            $data['reference'] ?? null,
            (int) $request->user()->id
        );

        return $this->ok($updated, "Fuel bill {$updated->bill_number} settled via {$updated->payout_channel}.");
    }

    public function billVoucherPdf(HrFuelBill $bill): Response
    {
        $pdf = $this->pdfService->fuelBillVoucherPdf($bill);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="fuel-voucher-'.$bill->bill_number.'.pdf"',
        ]);
    }

    // =========================================================================
    // Employee Self-Service (ESS) Fuel Entitlement & Claims
    // =========================================================================
    public function essFuel(Request $request): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->first();
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No employee profile linked to your account.'], 404);
        }

        return $this->ok([
            'quota' => $this->service->employeeQuotaSummary($employee),
            'bills' => HrFuelBill::with('payrollSession:id,code,name')
                ->where('employee_id', $employee->id)
                ->orderByDesc('bill_date')
                ->orderByDesc('id')
                ->limit(40)
                ->get(),
        ]);
    }

    public function essStoreBill(Request $request): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        $data = $this->validateBillInput($request, false);
        $data['auto_approve'] = false;

        $bill = $this->service->submitBill($employee, $data, $request->user()->id);

        return $this->ok($bill, "Fuel claim {$bill->bill_number} submitted for HR & Finance approval.", 201);
    }

    public function essBillPdf(Request $request, HrFuelBill $bill): Response
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $bill->employee_id === (int) $employee->id, 403);

        return $this->billVoucherPdf($bill);
    }

    protected function validateBillInput(Request $request, bool $requireEmployee): array
    {
        $rules = [
            'bill_date' => ['required', 'date'],
            'fuel_type' => ['nullable', 'in:PETROL,DIESEL,HOBC'],
            'rate_per_liter' => ['nullable', 'numeric', 'gt:0'],
            'payroll_session_id' => ['nullable', 'integer', TenantRule::exists('payroll_sessions')],
            'narration' => ['nullable', 'string', 'max:1000'],
            'auto_approve' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.receipt_no' => ['nullable', 'string', 'max:60'],
            'items.*.station' => ['nullable', 'string', 'max:120'],
            'items.*.odometer_km' => ['nullable', 'integer', 'min:0'],
            'items.*.liters' => ['nullable', 'numeric', 'min:0'],
            'items.*.amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.description' => ['nullable', 'string', 'max:250'],
        ];
        if ($requireEmployee) {
            $rules['employee_id'] = ['required', 'integer', TenantRule::exists('employees')];
        }

        return $request->validate($rules);
    }

    protected function ok(mixed $data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
