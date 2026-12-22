<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\LeaveEngineService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrLeaveBalance, HrLeaveRequest, HrLeaveType};
use App\Support\TenantRule;
use App\Tenancy\CompanyContext;
use Illuminate\Http\{JsonResponse, Request};

class HrLeaveController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $baseQuery = HrLeaveRequest::query();

        if ($from = $request->query('from_date')) {
            $baseQuery->whereDate('to_date', '>=', $from);
        }
        if ($to = $request->query('to_date')) {
            $baseQuery->whereDate('from_date', '<=', $to);
        }
        if ($ltId = $request->query('leave_type_id')) {
            $baseQuery->where('leave_type_id', $ltId);
        }
        if ($deptId = $request->query('department_id')) {
            $baseQuery->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($desigId = $request->query('designation_id')) {
            $baseQuery->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($locId = $request->query('location_id')) {
            $baseQuery->whereHas('employee', fn ($q) => $q->where('location_id', $locId));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('request_number', 'like', "%{$search}%")
                    ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', "%{$search}%")->orWhere('employee_code', 'like', "%{$search}%"));
            });
        }

        $stats = (clone $baseQuery)->selectRaw("
            COUNT(*) as total_count,
            SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN status = 'HOD_APPROVED' THEN 1 ELSE 0 END) as hod_approved_count,
            SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) as approved_count,
            SUM(CASE WHEN status IN ('REJECTED', 'CANCELLED') THEN 1 ELSE 0 END) as closed_count
        ")->first();

        $listQuery = (clone $baseQuery)->with([
            'employee:id,employee_code,name,photo_path,gender,department_id,designation_id,designation,location_id',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'employee.location:id,code,name',
            'leaveType:id,code,name,is_paid',
            'hodActor:id,name',
            'hrActor:id,name',
        ]);

        if ($status = $request->query('status')) {
            if ($status !== 'ALL') {
                $listQuery->where('status', $status);
            }
        }

        $perPage = min(100, max(10, (int) $request->query('per_page', 25)));
        $paginator = $listQuery->latest('id')->paginate($perPage);

        $payload = $paginator->toArray();
        $payload['counts'] = [
            'total' => (int) ($stats->total_count ?? 0),
            'pending' => (int) ($stats->pending_count ?? 0),
            'hod_approved' => (int) ($stats->hod_approved_count ?? 0),
            'approved' => (int) ($stats->approved_count ?? 0),
            'closed' => (int) ($stats->closed_count ?? 0),
        ];

        return $this->ok($payload);
    }

    public function store(Request $request, LeaveEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'leave_type_id' => ['required', 'integer', TenantRule::exists('hr_leave_types')],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'is_half_day' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $companyId = app(CompanyContext::class)->requireId();
            $attachmentPath = $request->file('attachment')->store("hr-leaves/company-{$companyId}", 'local');
        }

        $employee = Employee::with('shift')->findOrFail($data['employee_id']);
        $leaveType = HrLeaveType::findOrFail($data['leave_type_id']);

        $leave = $engine->applyLeave($employee, $leaveType, [
            ...$data,
            'attachment_path' => $attachmentPath,
        ], $request->user()->id);

        return $this->ok($leave, "Leave application {$leave->request_number} submitted.", 201);
    }

    public function decide(Request $request, HrLeaveRequest $leaveRequest, LeaveEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'stage' => ['required', 'in:HOD,HR'],
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $engine->decide($leaveRequest, $data['stage'], $data['decision'], $data['remarks'] ?? null, $request->user()->id);

        return $this->ok($updated, "Leave {$updated->request_number} {$data['decision']} at {$data['stage']} stage.");
    }

    public function cancel(Request $request, HrLeaveRequest $leaveRequest, LeaveEngineService $engine): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $updated = $engine->cancel($leaveRequest, $data['reason'] ?? null, $request->user()->id);

        return $this->ok($updated, "Leave {$updated->request_number} cancelled and balance restored.");
    }

    public function downloadAttachment(Request $request, int $leaveRequestId)
    {
        abort_unless($request->hasValidSignature(), 403, 'Invalid or expired attachment link.');
        $leave = HrLeaveRequest::withoutGlobalScopes()->findOrFail($leaveRequestId);
        abort_unless($leave->attachment_path, 404);

        $disk = \Illuminate\Support\Facades\Storage::disk('local')->exists($leave->attachment_path)
            ? 'local'
            : (\Illuminate\Support\Facades\Storage::disk('public')->exists($leave->attachment_path) ? 'public' : null);
        abort_unless($disk !== null, 404);

        return \Illuminate\Support\Facades\Storage::disk($disk)->response($leave->attachment_path, basename($leave->attachment_path));
    }

    public function balances(Request $request, LeaveEngineService $engine): JsonResponse
    {
        $year = (int) ($request->query('year') ?: now()->format('Y'));
        $engine->ensureLeaveTypes();

        if (! HrLeaveBalance::where('year', $year)->exists()) {
            $engine->allocateAnnualBalances($year);
        }

        $leaveTypes = HrLeaveType::where('is_active', true)->orderBy('id')->get(['id', 'code', 'name', 'annual_quota', 'is_paid', 'gender_restriction']);

        $empQuery = Employee::with([
            'department:id,code,name',
            'designationRef:id,title',
            'location:id,code,name',
            'leaveBalances' => fn ($q) => $q->where('year', $year),
        ])->whereIn('status', ['ACTIVE', 'PROBATION']);

        if ($deptId = $request->query('department_id')) {
            $empQuery->where('department_id', $deptId);
        }
        if ($desigId = $request->query('designation_id')) {
            $empQuery->where('designation_id', $desigId);
        }
        if ($locId = $request->query('location_id')) {
            $empQuery->where('location_id', $locId);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $empQuery->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('employee_code', 'like', "%{$search}%"));
        }

        $employees = $empQuery->orderBy('employee_code')->get()->map(function (Employee $emp) use ($leaveTypes) {
            $byType = $emp->leaveBalances->keyBy('leave_type_id');
            $quotas = [];
            foreach ($leaveTypes as $lt) {
                $b = $byType->get($lt->id);
                $quotas[$lt->code] = $b ? [
                    'balance_id' => $b->id,
                    'allocated' => (float) $b->allocated_days,
                    'carry_forward' => (float) $b->carry_forward_days,
                    'total' => (float) $b->allocated_days + (float) $b->carry_forward_days,
                    'used' => (float) $b->used_days,
                    'pending' => (float) $b->pending_days,
                    'remaining' => (float) $b->remaining_days,
                ] : null;
            }

            return [
                'employee_id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'gender' => $emp->gender,
                'photo_url' => $emp->photo_url,
                'designation' => $emp->designationRef?->title ?? $emp->designation ?? '—',
                'department' => $emp->department?->name ?? 'Unassigned',
                'location' => $emp->location?->name ?? '—',
                'quotas' => $quotas,
            ];
        });

        return $this->ok([
            'year' => $year,
            'leave_types' => $leaveTypes,
            'rows' => $employees,
        ]);
    }

    public function employeeBalances(Request $request, Employee $employee, LeaveEngineService $engine): JsonResponse
    {
        $year = (int) ($request->query('year') ?: now()->format('Y'));
        if (! HrLeaveBalance::where('employee_id', $employee->id)->where('year', $year)->exists()) {
            $engine->allocateAnnualBalances($year);
        }

        $balances = HrLeaveBalance::with('leaveType:id,code,name,is_paid,gender_restriction,requires_document')
            ->where('employee_id', $employee->id)
            ->where('year', $year)
            ->get();

        return $this->ok(['year' => $year, 'employee_gender' => $employee->gender, 'balances' => $balances]);
    }

    public function allocateBalances(Request $request, LeaveEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'carry_forward' => ['sometimes', 'boolean'],
        ]);

        $res = $engine->allocateAnnualBalances((int) $data['year'], $data['department_id'] ?? null, (bool) ($data['carry_forward'] ?? false));

        return $this->ok($res, "Allocated {$data['year']} leave balances for {$res['employees_count']} employee(s).");
    }

    public function assignBalance(Request $request, LeaveEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'leave_type_id' => ['required', 'integer', TenantRule::exists('hr_leave_types')],
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'allocated_days' => ['required', 'numeric', 'min:0', 'max:365'],
            'carry_forward_days' => ['nullable', 'numeric', 'min:0', 'max:365'],
        ]);

        $emp = Employee::findOrFail($data['employee_id']);
        $lt = HrLeaveType::findOrFail($data['leave_type_id']);
        $balance = $engine->assignBalance($emp, $lt, (int) $data['year'], (float) $data['allocated_days'], (float) ($data['carry_forward_days'] ?? 0));

        return $this->ok($balance, 'Employee leave balance updated.');
    }

    // --- Employee Self-Service Leaves ---
    public function essLeaves(Request $request, LeaveEngineService $engine): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->first();
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No employee profile linked to your account.'], 404);
        }

        $year = (int) now()->format('Y');
        if (! HrLeaveBalance::where('employee_id', $employee->id)->where('year', $year)->exists()) {
            $engine->allocateAnnualBalances($year);
        }

        return $this->ok([
            'year' => $year,
            'balances' => HrLeaveBalance::with('leaveType:id,code,name,is_paid,gender_restriction')
                ->where('employee_id', $employee->id)
                ->where('year', $year)
                ->get(),
            'requests' => HrLeaveRequest::with('leaveType:id,code,name')
                ->where('employee_id', $employee->id)
                ->latest('id')
                ->limit(30)
                ->get(),
        ]);
    }

    public function essApplyLeave(Request $request, LeaveEngineService $engine): JsonResponse
    {
        $employee = Employee::with('shift')->where('user_id', $request->user()->id)->firstOrFail();
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', TenantRule::exists('hr_leave_types')],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'is_half_day' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $leaveType = HrLeaveType::findOrFail($data['leave_type_id']);
        $leave = $engine->applyLeave($employee, $leaveType, $data, $request->user()->id);

        return $this->ok($leave, "Your leave request {$leave->request_number} has been submitted.", 201);
    }

    private function ok($data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
