<?php

namespace App\Http\Controllers\Api;

use App\Domain\Payroll\Services\SalaryRevisionService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrPayrollAdjustment, HrSalaryRevision};
use App\Services\Pdf\SalaryIncrementPdfService;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class PayrollSalaryController extends Controller
{
    public function __construct(
        protected SalaryRevisionService $service,
        protected SalaryIncrementPdfService $pdfService,
    ) {}

    /**
     * Employee Salaries Directory with cascading filters + KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $baseQuery = Employee::query()
            ->with([
                'department:id,code,name',
                'designationRef:id,title,department_id',
                'location:id,name,city',
                'shift:id,name',
            ])
            ->withCount('salaryRevisions');

        if ($request->filled('status') && $request->string('status')->toString() !== 'ALL') {
            $baseQuery->where('status', $request->string('status')->toString());
        } else {
            $baseQuery->whereIn('status', ['ACTIVE', 'PROBATION', 'SUSPENDED']);
        }

        if ($request->filled('department_id')) {
            $baseQuery->where('department_id', (int) $request->input('department_id'));
        }
        if ($request->filled('designation_id')) {
            $baseQuery->where('designation_id', (int) $request->input('designation_id'));
        }
        if ($request->filled('location_id')) {
            $baseQuery->where('location_id', (int) $request->input('location_id'));
        }
        if ($request->filled('payroll_session_id')) {
            $query->where('payroll_session_id', (int) $request->input('payroll_session_id'));
        }
        if ($request->filled('employee_id')) {
            $baseQuery->where('id', (int) $request->input('employee_id'));
        }
        if ($request->filled('payment_mode')) {
            $baseQuery->where('payment_mode', $request->string('payment_mode')->toString());
        }
        if ($request->filled('search')) {
            $q = '%'.trim((string) $request->input('search')).'%';
            $baseQuery->where(function ($sub) use ($q) {
                $sub->where('name', 'like', $q)
                    ->orWhere('employee_code', 'like', $q)
                    ->orWhere('designation', 'like', $q)
                    ->orWhere('cnic', 'like', $q);
            });
        }

        $employees = $baseQuery->orderBy('name')->get();

        // Latest applied/pending revision per employee for quick table context
        $latestRevisions = HrSalaryRevision::query()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id')
            ->map->first();

        $rows = $employees->map(function (Employee $emp) use ($latestRevisions) {
            $rates = $this->service->computeRates((int) $emp->base_salary_minor);
            /** @var HrSalaryRevision|null $latest */
            $latest = $latestRevisions->get($emp->id);

            return [
                'id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'photo_url' => $emp->photo_url,
                'status' => $emp->status,
                'employment_type' => $emp->employment_type,
                'department_id' => $emp->department_id,
                'department' => $emp->department,
                'designation_id' => $emp->designation_id,
                'designation' => $emp->designationRef?->title ?? $emp->designation,
                'location_id' => $emp->location_id,
                'location' => $emp->location,
                'base_salary_minor' => (int) $emp->base_salary_minor,
                'stipend_minor' => (int) $emp->stipend_minor,
                'total_fixed_minor' => (int) ($emp->base_salary_minor + $emp->stipend_minor),
                'per_day_minor' => $rates['per_day_minor'],
                'per_hour_minor' => $rates['per_hour_minor'],
                'payment_mode' => $emp->payment_mode ?? 'BANK',
                'bank_name' => $emp->bank_name,
                'bank_account_title' => $emp->bank_account_title,
                'bank_account_number' => $emp->bank_account_number,
                'iban' => $emp->iban,
                'tax_exempt' => (bool) $emp->tax_exempt,
                'eobi_enabled' => (bool) $emp->eobi_enabled,
                'pf_enabled' => (bool) $emp->pf_enabled,
                'pf_employee_percent' => (float) ($emp->pf_employee_percent ?? 0),
                'pf_employer_percent' => (float) ($emp->pf_employer_percent ?? 0),
                'last_salary_revised_at' => $emp->last_salary_revised_at?->toDateString() ?? $latest?->effective_date?->toDateString(),
                'last_increment_minor' => (int) ($emp->last_increment_minor ?: ($latest?->increment_minor ?? 0)),
                'last_increment_percent' => $latest?->increment_percent ?? 0,
                'last_revision_id' => $latest?->id,
                'last_revision_number' => $latest?->revision_number,
                'last_remarks' => $latest?->remarks,
                'revisions_count' => (int) $emp->salary_revisions_count,
            ];
        })->values();

        // Company-wide executive KPIs
        $activeAll = Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->where('is_active', true)->get();
        $ytdRevisions = HrSalaryRevision::where('status', 'APPLIED')
            ->whereYear('effective_date', now()->year)
            ->get();
        $pendingCount = HrSalaryRevision::where('status', 'PENDING')->count();

        $totalBase = (int) $activeAll->sum('base_salary_minor');
        $totalStipend = (int) $activeAll->sum('stipend_minor');
        $staffCount = $activeAll->count();

        return $this->ok([
            'summary' => [
                'staff_count' => $staffCount,
                'total_base_minor' => $totalBase,
                'total_stipend_minor' => $totalStipend,
                'total_fixed_minor' => $totalBase + $totalStipend,
                'average_salary_minor' => $staffCount > 0 ? (int) round($totalBase / $staffCount) : 0,
                'ytd_increments_count' => $ytdRevisions->count(),
                'ytd_increment_monthly_minor' => (int) $ytdRevisions->sum('increment_minor'),
                'pending_revisions_count' => $pendingCount,
            ],
            'data' => $rows,
        ]);
    }

    /**
     * Single Employee Salary Profile + Complete Revision History + Recurring Components.
     */
    public function show(Employee $employee): JsonResponse
    {
        $employee->load([
            'department:id,code,name',
            'designationRef:id,title',
            'location:id,name,city',
            'shift:id,name',
            'salaryRevisions.creator:id,name',
            'salaryRevisions.approver:id,name',
        ]);

        $rates = $this->service->computeRates((int) $employee->base_salary_minor);
        $recurringComponents = HrPayrollAdjustment::where('employee_id', $employee->id)
            ->whereIn('status', ['APPROVED', 'APPLIED'])
            ->where('is_recurring', true)
            ->orderBy('direction')
            ->orderBy('category')
            ->get();

        return $this->ok([
            'employee' => $employee,
            'rates' => $rates,
            'recurring_components' => $recurringComponents,
            'revisions' => $employee->salaryRevisions,
        ]);
    }

    /**
     * Revise / Increment a single employee's salary (and optionally stipend / bank / statutory settings).
     */
    public function revise(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'payroll_session_id' => ['nullable', 'integer'],
            'change_mode' => ['required', Rule::in(SalaryRevisionService::CHANGE_MODES)],
            'value' => ['required', 'numeric'],
            'new_stipend' => ['nullable', 'numeric', 'min:0'],
            'revision_type' => ['required', Rule::in(SalaryRevisionService::REVISION_TYPES)],
            'effective_date' => ['required', 'date'],
            'apply_immediately' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'payment_mode' => ['nullable', Rule::in(['BANK', 'CASH'])],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_title' => ['nullable', 'string', 'max:120'],
            'bank_account_number' => ['nullable', 'string', 'max:80'],
            'iban' => ['nullable', 'string', 'max:60'],
            'tax_exempt' => ['sometimes', 'boolean'],
            'eobi_enabled' => ['sometimes', 'boolean'],
            'pf_enabled' => ['sometimes', 'boolean'],
            'pf_employee_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'pf_employer_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
        ]);

        try {
            $revision = $this->service->reviseEmployeeSalary($employee, $data, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $msg = $revision->status === 'APPLIED'
            ? "Salary revised ({$revision->revision_number}) and applied to {$employee->name}."
            : "Salary revision ({$revision->revision_number}) submitted for approval.";

        return $this->ok($revision, $msg, 201);
    }

    /**
     * Preview or execute a bulk salary increment across filtered employees.
     */
    public function bulkIncrement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'change_mode' => ['required', Rule::in(['PERCENTAGE', 'FIXED_AMOUNT'])],
            'value' => ['required', 'numeric'],
            'revision_type' => ['required', Rule::in(SalaryRevisionService::REVISION_TYPES)],
            'effective_date' => ['required', 'date'],
            'dry_run' => ['sometimes', 'boolean'],
            'apply_immediately' => ['sometimes', 'boolean'],
            'department_id' => ['nullable', 'integer'],
            'designation_id' => ['nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'employment_type' => ['nullable', 'string', 'max:30'],
            'employee_ids' => ['nullable', 'array'],
            'employee_ids.*' => ['integer'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->service->bulkIncrement($data, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $msg = $result['dry_run']
            ? "Preview generated for {$result['affected_count']} employee(s)."
            : "Bulk increment {$result['batch_code']} processed for {$result['affected_count']} employee(s).";

        return $this->ok($result, $msg, $result['dry_run'] ? 200 : 201);
    }

    /**
     * Full Salary Revisions & Increments Audit Ledger.
     */
    public function revisions(Request $request): JsonResponse
    {
        $query = HrSalaryRevision::with([
            'employee:id,employee_code,name,department_id,designation_id,designation,location_id',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'creator:id,name',
            'approver:id,name',
        ])
            ->orderByDesc('effective_date')
            ->orderByDesc('id');

        if ($request->filled('payroll_session_id')) {
            $query->where('payroll_session_id', (int) $request->input('payroll_session_id'));
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }
        if ($request->filled('department_id')) {
            $deptId = (int) $request->input('department_id');
            $query->whereHas('employee', fn ($e) => $e->where('department_id', $deptId));
        }
        if ($request->filled('designation_id')) {
            $desigId = (int) $request->input('designation_id');
            $query->whereHas('employee', fn ($e) => $e->where('designation_id', $desigId));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('revision_type')) {
            $query->where('revision_type', $request->string('revision_type')->toString());
        }
        if ($request->filled('year')) {
            $query->whereYear('effective_date', (int) $request->input('year'));
        }

        return $this->ok($query->limit(250)->get());
    }

    public function approve(Request $request, HrSalaryRevision $revision): JsonResponse
    {
        try {
            $updated = $this->service->approveRevision($revision, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->ok($updated, "Salary revision {$updated->revision_number} approved and applied.");
    }

    public function reject(Request $request, HrSalaryRevision $revision): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $updated = $this->service->rejectRevision($revision, $data['reason'] ?? null, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->ok($updated, "Salary revision {$updated->revision_number} rejected.");
    }

    public function letterPdf(HrSalaryRevision $revision): Response
    {
        $pdf = $this->pdfService->incrementLetter($revision);
        $file = 'salary-revision-'.$revision->revision_number.'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$file.'"',
        ]);
    }

    protected function ok(mixed $data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
