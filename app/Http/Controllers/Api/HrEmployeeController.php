<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{
    Employee,
    HrAttendanceRecord,
    HrDepartment,
    HrDesignation,
    HrEmployeeDocument,
    HrEmployeeExperience,
    HrEmployeeQualification,
    HrEmployeeStatusLog,
    User
};
use App\Services\Pdf\HrCertificatePdfService;
use App\Support\TenantRule;
use App\Tenancy\CompanyContext;
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Support\Facades\{DB, Hash, Storage};
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class HrEmployeeController extends Controller
{
    public function dashboard(): JsonResponse
    {
        if (HrDepartment::doesntExist()) {
            HrFoundationSeeder::seedForActiveCompany();
        }

        $employees = Employee::with(['department:id,code,name', 'designationRef:id,title', 'location:id,code,name'])
            ->get();

        $activeStatuses = ['ACTIVE', 'PROBATION'];
        $activeEmployees = $employees->whereIn('status', $activeStatuses);
        $monthlyPayrollMinor = (int) $activeEmployees->sum(fn (Employee $e) => $e->base_salary_minor + $e->stipend_minor);

        $statusCounts = [
            'total' => $employees->count(),
            'active' => $employees->where('status', 'ACTIVE')->count(),
            'probation' => $employees->where('status', 'PROBATION')->count(),
            'contractual' => $activeEmployees->where('employment_type', 'CONTRACT')->count(),
            'suspended' => $employees->where('status', 'SUSPENDED')->count(),
            'resigned' => $employees->where('status', 'RESIGNED')->count(),
            'terminated' => $employees->where('status', 'TERMINATED')->count(),
            'exited' => $employees->whereIn('status', ['RESIGNED', 'TERMINATED'])->count(),
        ];

        $departments = HrDepartment::with('hod:id,employee_code,name')
            ->withCount(['employees' => fn ($q) => $q->whereIn('status', $activeStatuses)])
            ->orderByDesc('employees_count')
            ->get()
            ->map(fn (HrDepartment $d) => [
                'id' => $d->id,
                'code' => $d->code,
                'name' => $d->name,
                'hod_name' => $d->hod?->name,
                'headcount' => $d->employees_count,
                'share_percent' => $activeEmployees->count() > 0 ? round(($d->employees_count / $activeEmployees->count()) * 100, 1) : 0,
            ]);

        $employmentTypes = $activeEmployees
            ->groupBy(fn (Employee $e) => $e->employment_type ?: 'PERMANENT')
            ->map(fn ($group, $type) => ['type' => $type, 'count' => $group->count()])
            ->values();

        $genderBreakdown = $activeEmployees
            ->groupBy(fn (Employee $e) => $e->gender ?: 'UNSPECIFIED')
            ->map(fn ($group, $gender) => ['gender' => $gender, 'count' => $group->count()])
            ->values();

        $today = now()->startOfDay();
        $in45Days = now()->addDays(45)->endOfDay();
        $in30Days = now()->addDays(30)->endOfDay();

        // Expiring CNICs + Uploaded Documents + Probation + Contracts
        $expiringAlerts = collect();
        $probationWatchlist = collect();
        $cnicWatchlist = collect();
        $contractWatchlist = collect();

        foreach ($activeEmployees as $emp) {
            $desig = $emp->designationRef?->title ?? $emp->designation ?? '—';
            $deptName = $emp->department?->name ?? 'Unassigned';

            if ($emp->cnic_expiry_date && $emp->cnic_expiry_date->lte($in45Days)) {
                $daysLeft = (int) $today->diffInDays($emp->cnic_expiry_date, false);
                $row = [
                    'category' => 'CNIC',
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->name,
                    'designation' => $desig,
                    'department' => $deptName,
                    'title' => 'CNIC Expiry ('.$emp->cnic.')',
                    'due_date' => $emp->cnic_expiry_date->toDateString(),
                    'days_left' => $daysLeft,
                    'severity' => $daysLeft < 0 ? 'EXPIRED' : ($daysLeft <= 15 ? 'CRITICAL' : 'WARNING'),
                ];
                $expiringAlerts->push($row);
                $cnicWatchlist->push($row);
            }
            if ($emp->status === 'PROBATION' && $emp->probation_end_date && $emp->probation_end_date->lte($in30Days)) {
                $daysLeft = (int) $today->diffInDays($emp->probation_end_date, false);
                $row = [
                    'category' => 'PROBATION',
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->name,
                    'designation' => $desig,
                    'department' => $deptName,
                    'title' => 'Probation Confirmation Due',
                    'due_date' => $emp->probation_end_date->toDateString(),
                    'days_left' => $daysLeft,
                    'severity' => $daysLeft <= 7 ? 'CRITICAL' : 'WARNING',
                ];
                $expiringAlerts->push($row);
                $probationWatchlist->push($row);
            }
            if ($emp->contract_end_date && $emp->contract_end_date->lte($in45Days)) {
                $daysLeft = (int) $today->diffInDays($emp->contract_end_date, false);
                $row = [
                    'category' => 'CONTRACT',
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->name,
                    'designation' => $desig,
                    'department' => $deptName,
                    'title' => 'Employment Contract Expiry',
                    'due_date' => $emp->contract_end_date->toDateString(),
                    'days_left' => $daysLeft,
                    'severity' => $daysLeft <= 15 ? 'CRITICAL' : 'WARNING',
                ];
                $expiringAlerts->push($row);
                $contractWatchlist->push($row);
            }
        }

        $expiringDocs = HrEmployeeDocument::with(['employee.department:id,name', 'employee.designationRef:id,title'])
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', $in45Days->toDateString())
            ->get();

        foreach ($expiringDocs as $doc) {
            if (! $doc->employee || ! in_array($doc->employee->status, $activeStatuses, true)) {
                continue;
            }
            $daysLeft = (int) $today->diffInDays($doc->expiry_date, false);
            $expiringAlerts->push([
                'category' => 'DOCUMENT',
                'employee_id' => $doc->employee->id,
                'employee_code' => $doc->employee->employee_code,
                'employee_name' => $doc->employee->name,
                'designation' => $doc->employee->designationRef?->title ?? $doc->employee->designation ?? '—',
                'department' => $doc->employee->department?->name ?? 'Unassigned',
                'title' => $doc->title.' ('.$doc->document_type.')',
                'due_date' => $doc->expiry_date->toDateString(),
                'days_left' => $daysLeft,
                'severity' => $daysLeft < 0 ? 'EXPIRED' : ($daysLeft <= 15 ? 'CRITICAL' : 'WARNING'),
            ]);
        }

        // Data Hygiene & Composite Compliance Score (just like sag-erp Compliance Center, improved!)
        $activeCount = max(1, $activeEmployees->count());
        $missingCnic = $activeEmployees->filter(fn (Employee $e) => empty($e->cnic))->count();
        $missingBank = $activeEmployees->filter(fn (Employee $e) => $e->payment_mode === 'BANK' && empty($e->bank_account_number) && empty($e->iban))->count();
        $missingShift = $activeEmployees->filter(fn (Employee $e) => empty($e->shift_id))->count();
        $avgCompletion = $activeEmployees->count() > 0
            ? (int) round($activeEmployees->avg(fn (Employee $e) => $e->profile_completion))
            : 100;

        $penalty = min(100,
            ($cnicWatchlist->count() * 8)
            + ($probationWatchlist->count() * 6)
            + ($contractWatchlist->count() * 6)
            + ($missingCnic * 5)
            + ($missingBank * 4)
            + ($missingShift * 3)
            + ($statusCounts['suspended'] * 5)
            + max(0, (int) round((100 - $avgCompletion) * 0.25))
        );
        $complianceScore = $activeEmployees->count() === 0 ? 100 : max(15, 100 - $penalty);
        $complianceGrade = $complianceScore >= 90 ? 'Excellent' : ($complianceScore >= 75 ? 'Good' : ($complianceScore >= 55 ? 'Needs Review' : 'Action Required'));
        $complianceTone = $complianceScore >= 90 ? 'success' : ($complianceScore >= 75 ? 'info' : ($complianceScore >= 55 ? 'warning' : 'danger'));

        $complianceIssues = [
            ['key' => 'cnic_expiring', 'label' => 'CNIC Expiry Watchlist', 'hint' => 'Expiring within 45 days or overdue', 'count' => $cnicWatchlist->count(), 'severity' => $cnicWatchlist->count() > 0 ? 'danger' : 'success', 'filter' => ['tab' => 'cnic']],
            ['key' => 'probation_due', 'label' => 'Probation Reviews Due', 'hint' => 'Confirmation decisions needed within 30 days', 'count' => $probationWatchlist->count(), 'severity' => $probationWatchlist->count() > 0 ? 'warning' : 'success', 'filter' => ['status' => 'PROBATION']],
            ['key' => 'contract_expiring', 'label' => 'Contract Renewals Due', 'hint' => 'Fixed-term contracts ending within 45 days', 'count' => $contractWatchlist->count(), 'severity' => $contractWatchlist->count() > 0 ? 'warning' : 'success', 'filter' => ['employment_type' => 'CONTRACT']],
            ['key' => 'missing_cnic', 'label' => 'Missing National ID / CNIC', 'hint' => 'Active employees without CNIC on record', 'count' => $missingCnic, 'severity' => $missingCnic > 0 ? 'warning' : 'success', 'filter' => ['missing_field' => 'cnic']],
            ['key' => 'missing_bank', 'label' => 'Missing Bank Account Details', 'hint' => 'Bank-mode staff missing account or IBAN', 'count' => $missingBank, 'severity' => $missingBank > 0 ? 'warning' : 'success', 'filter' => ['missing_field' => 'bank']],
            ['key' => 'missing_shift', 'label' => 'Unassigned Work Shift', 'hint' => 'Active staff without a shift schedule', 'count' => $missingShift, 'severity' => $missingShift > 0 ? 'info' : 'success', 'filter' => ['missing_field' => 'shift']],
        ];

        // 12-Month Workforce Movement (Hires vs Exits)
        $year = (int) now()->format('Y');
        $months = [];
        $hiredYtd = 0;
        $exitsYtd = 0;
        for ($m = 1; $m <= 12; $m++) {
            $hired = $employees->filter(fn (Employee $e) => $e->joining_date && (int) $e->joining_date->format('Y') === $year && (int) $e->joining_date->format('n') === $m)->count();
            $exited = $employees->filter(fn (Employee $e) => $e->exit_date && (int) $e->exit_date->format('Y') === $year && (int) $e->exit_date->format('n') === $m)->count();
            $hiredYtd += $hired;
            $exitsYtd += $exited;
            $months[] = [
                'month' => $m,
                'label' => date('M', mktime(0, 0, 0, $m, 1)),
                'hired' => $hired,
                'exited' => $exited,
            ];
        }

        $recentHires = Employee::with(['department:id,code,name', 'designationRef:id,title', 'location:id,code,name'])
            ->orderByDesc('joining_date')
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        // Today's Live Attendance Pulse + Department Presence Breakdown
        $todayRecords = HrAttendanceRecord::with('employee:id,department_id')
            ->whereDate('attendance_date', $today->toDateString())
            ->get();
        $attPresent = $todayRecords->whereIn('status', ['P', 'HD'])->count();
        $attLate = $todayRecords->where('status', 'L')->count();
        $attAbsent = $todayRecords->where('status', 'A')->count();
        $attLeave = $todayRecords->where('status', 'LE')->count();
        $attHoliday = $todayRecords->where('status', 'H')->count();
        $attWeeklyOff = $todayRecords->where('status', 'WO')->count();
        $attExempted = $todayRecords->where('status', 'E')->count();
        $attTotal = $todayRecords->count();
        $attRate = $attTotal > 0 ? round((($attPresent + $attLate + $attExempted) / $attTotal) * 100, 1) : 0;

        $deptAttendance = $departments->map(function (array $dept) use ($todayRecords) {
            $deptRecs = $todayRecords->filter(fn ($r) => (int) ($r->employee?->department_id ?? 0) === (int) $dept['id']);
            $present = $deptRecs->whereIn('status', ['P', 'L', 'HD', 'E'])->count();
            $absent = $deptRecs->where('status', 'A')->count();
            $leave = $deptRecs->where('status', 'LE')->count();
            $total = max($dept['headcount'], $deptRecs->count());

            return [
                'id' => $dept['id'],
                'name' => $dept['name'],
                'total' => $total,
                'present' => $present,
                'absent' => $absent,
                'leave' => $leave,
                'rate' => $total > 0 ? round(($present / $total) * 100) : 0,
            ];
        })->values();

        return $this->ok([
            'summary' => [
                ...$statusCounts,
                'active_headcount' => $activeEmployees->count(),
                'monthly_payroll_minor' => $monthlyPayrollMinor,
                'departments_count' => $departments->count(),
                'alerts_count' => $expiringAlerts->count(),
                'ess_enabled_count' => $activeEmployees->whereNotNull('user_id')->count(),
                'avg_profile_completion' => $avgCompletion,
            ],
            'today_attendance' => [
                'date' => $today->toDateString(),
                'total' => $attTotal,
                'present' => $attPresent,
                'late' => $attLate,
                'absent' => $attAbsent,
                'leave' => $attLeave,
                'holiday' => $attHoliday,
                'weekly_off' => $attWeeklyOff,
                'exempted' => $attExempted,
                'attendance_rate' => $attRate,
            ],
            'department_attendance' => $deptAttendance,
            'compliance' => [
                'score' => $complianceScore,
                'grade' => $complianceGrade,
                'tone' => $complianceTone,
                'issues' => $complianceIssues,
                'probation_watchlist' => $probationWatchlist->sortBy('days_left')->values(),
                'cnic_watchlist' => $cnicWatchlist->sortBy('days_left')->values(),
                'contract_watchlist' => $contractWatchlist->sortBy('days_left')->values(),
            ],
            'workforce_movement' => [
                'year' => $year,
                'months' => $months,
                'hired_ytd' => $hiredYtd,
                'exits_ytd' => $exitsYtd,
                'net_ytd' => $hiredYtd - $exitsYtd,
            ],
            'departments' => $departments,
            'employment_types' => $employmentTypes,
            'gender_breakdown' => $genderBreakdown,
            'alerts' => $expiringAlerts->sortBy('days_left')->values(),
            'recent_hires' => $recentHires,
        ]);
    }

    public function orgChart(): JsonResponse
    {
        $employees = Employee::with(['department:id,code,name', 'designationRef:id,title,grade', 'location:id,code,name'])
            ->whereIn('status', ['ACTIVE', 'PROBATION'])
            ->orderBy('employee_code')
            ->get();

        $byId = $employees->keyBy('id');
        $childrenMap = [];
        $roots = [];

        foreach ($employees as $emp) {
            $managerId = $emp->reporting_manager_id;
            if ($managerId && $managerId !== $emp->id && $byId->has($managerId)) {
                $childrenMap[$managerId][] = $emp;
            } else {
                $roots[] = $emp;
            }
        }

        $buildNode = function (Employee $emp, array $visited = []) use (&$buildNode, $childrenMap): array {
            $visited[] = $emp->id;
            $kids = [];
            foreach ($childrenMap[$emp->id] ?? [] as $child) {
                if (! in_array($child->id, $visited, true)) {
                    $kids[] = $buildNode($child, $visited);
                }
            }

            return [
                'id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'designation' => $emp->designationRef?->title ?? $emp->designation ?? 'Staff Member',
                'department' => $emp->department?->name ?? 'General',
                'department_code' => $emp->department?->code ?? 'GEN',
                'location' => $emp->location?->name ?? '',
                'status' => $emp->status,
                'photo_url' => $emp->photo_url,
                'direct_reports_count' => count($kids),
                'children' => $kids,
            ];
        };

        return $this->ok([
            'total_active' => $employees->count(),
            'roots' => array_map(fn (Employee $r) => $buildNode($r), $roots),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Employee::with([
            'department:id,code,name',
            'designationRef:id,title,grade',
            'location:id,code,name',
            'shift:id,code,name,start_time,end_time',
            'reportingManager:id,employee_code,name',
            'user:id,name,email,is_active',
        ]);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('employee_code', 'like', "%{$search}%")
                    ->orWhere('cnic', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('biometric_code', 'like', "%{$search}%");
            });
        }

        if ($deptId = $request->query('department_id')) {
            $query->where('department_id', $deptId);
        }
        if ($desigId = $request->query('designation_id')) {
            $query->where('designation_id', $desigId);
        }
        if ($locationId = $request->query('location_id')) {
            $query->where('location_id', $locationId);
        }
        if ($status = $request->query('status')) {
            if ($status === 'EXITED') {
                $query->whereIn('status', ['RESIGNED', 'TERMINATED']);
            } else {
                $query->where('status', $status);
            }
        }
        if ($empType = $request->query('employment_type')) {
            $query->where('employment_type', $empType);
        }
        if ($gender = $request->query('gender')) {
            $query->where('gender', $gender);
        }
        if ($cnic = trim((string) $request->query('cnic', ''))) {
            $query->where('cnic', 'like', "%{$cnic}%");
        }
        if ($bio = trim((string) $request->query('biometric_code', ''))) {
            $query->where('biometric_code', 'like', "%{$bio}%");
        }
        if ($request->filled('min_salary')) {
            $query->where('base_salary_minor', '>=', (int) round(((float) $request->query('min_salary')) * 100));
        }
        if ($request->filled('max_salary')) {
            $query->where('base_salary_minor', '<=', (int) round(((float) $request->query('max_salary')) * 100));
        }
        if ($request->query('has_ess') === 'yes') {
            $query->whereNotNull('user_id');
        } elseif ($request->query('has_ess') === 'no') {
            $query->whereNull('user_id');
        }
        if ($missing = $request->query('missing_field')) {
            if ($missing === 'cnic') {
                $query->whereIn('status', ['ACTIVE', 'PROBATION'])->where(fn ($q) => $q->whereNull('cnic')->orWhere('cnic', ''));
            } elseif ($missing === 'bank') {
                $query->whereIn('status', ['ACTIVE', 'PROBATION'])->where('payment_mode', 'BANK')->whereNull('bank_account_number')->whereNull('iban');
            } elseif ($missing === 'shift') {
                $query->whereIn('status', ['ACTIVE', 'PROBATION'])->whereNull('shift_id');
            }
        }

        $perPage = min(100, max(10, (int) $request->query('per_page', 25)));
        $paginator = $query->orderBy('employee_code')->paginate($perPage);

        $allStats = Employee::selectRaw("
            COUNT(*) as total_count,
            SUM(CASE WHEN status = 'ACTIVE' THEN 1 ELSE 0 END) as active_count,
            SUM(CASE WHEN status = 'PROBATION' THEN 1 ELSE 0 END) as probation_count,
            SUM(CASE WHEN employment_type = 'CONTRACT' AND status IN ('ACTIVE','PROBATION') THEN 1 ELSE 0 END) as contractual_count,
            SUM(CASE WHEN status = 'SUSPENDED' THEN 1 ELSE 0 END) as suspended_count,
            SUM(CASE WHEN status = 'RESIGNED' THEN 1 ELSE 0 END) as resigned_count,
            SUM(CASE WHEN status = 'TERMINATED' THEN 1 ELSE 0 END) as terminated_count
        ")->first();

        $payload = $paginator->toArray();
        $payload['counts'] = [
            'total' => (int) ($allStats->total_count ?? 0),
            'active' => (int) ($allStats->active_count ?? 0),
            'probation' => (int) ($allStats->probation_count ?? 0),
            'contractual' => (int) ($allStats->contractual_count ?? 0),
            'suspended' => (int) ($allStats->suspended_count ?? 0),
            'resigned' => (int) ($allStats->resigned_count ?? 0),
            'terminated' => (int) ($allStats->terminated_count ?? 0),
        ];

        return $this->ok($payload);
    }

    public function show(Employee $employee): JsonResponse
    {
        $employee->load([
            'department.hod:id,employee_code,name',
            'designationRef',
            'location',
            'shift',
            'reportingManager:id,employee_code,name,designation',
            'directReports:id,employee_code,name,designation,status',
            'qualifications',
            'experiences',
            'documents.uploader:id,name',
            'statusLogs.actor:id,name',
            'loans',
            'payrollItems.payrollRun',
            'salaryRevisions' => fn ($q) => $q->with('approver:id,name')->limit(20),
            'activeRosterEnrollment.roster',
            'attendanceRecords' => fn ($q) => $q->limit(30),
            'leaveBalances' => fn ($q) => $q->with('leaveType:id,code,name,is_paid')->where('year', (int) now()->format('Y')),
            'leaveRequests' => fn ($q) => $q->with('leaveType:id,code,name')->limit(20),
            'warnings' => fn ($q) => $q->with(['warningReason:id,name,severity', 'issuer:id,name'])->limit(25),
            'performanceEvaluations' => fn ($q) => $q->with(['template:id,code,name', 'reviewer:id,employee_code,name'])->limit(25),
            'finalSettlements' => fn ($q) => $q->with('clearances')->limit(10),
            'fuelAllowance',
            'fuelBills' => fn ($q) => $q->limit(20),
            'user:id,name,email,is_active',
        ]);

        return $this->ok($employee);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateEmployee($request);

        $employee = DB::transaction(function () use ($data, $request) {
            $designationTitle = $data['designation'] ?? null;
            if (! empty($data['designation_id'])) {
                $designationTitle = HrDesignation::find($data['designation_id'])?->title ?? $designationTitle;
            }

            $userId = $data['user_id'] ?? null;
            if (! $userId && ! empty($data['create_portal_account'])) {
                $userId = $this->createPortalUser($data, $request->user());
            }

            $status = $data['status'] ?? ($data['employment_type'] === 'PROBATION' ? 'PROBATION' : 'ACTIVE');

            $employee = Employee::create([
                'user_id' => $userId,
                'employee_code' => strtoupper(trim($data['employee_code'])),
                'name' => trim($data['name']),
                'father_or_spouse_name' => $data['father_or_spouse_name'] ?? null,
                'cnic' => $data['cnic'] ?? null,
                'cnic_expiry_date' => $data['cnic_expiry_date'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'marital_status' => $data['marital_status'] ?? null,
                'blood_group' => $data['blood_group'] ?? null,
                'email' => $data['email'] ?? null,
                'personal_email' => $data['personal_email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
                'address' => $data['address'] ?? null,
                'designation' => $designationTitle,
                'department_id' => $data['department_id'] ?? null,
                'designation_id' => $data['designation_id'] ?? null,
                'location_id' => $data['location_id'] ?? null,
                'shift_id' => $data['shift_id'] ?? null,
                'reporting_manager_id' => $data['reporting_manager_id'] ?? null,
                'biometric_code' => $data['biometric_code'] ?? null,
                'employment_type' => $data['employment_type'] ?? 'PERMANENT',
                'joining_date' => $data['joining_date'] ?? now()->toDateString(),
                'probation_end_date' => $data['probation_end_date'] ?? null,
                'confirmation_date' => $data['confirmation_date'] ?? null,
                'contract_end_date' => $data['contract_end_date'] ?? null,
                'exit_date' => $data['exit_date'] ?? null,
                'status' => $status,
                'status_changed_at' => $data['joining_date'] ?? now()->toDateString(),
                'base_salary_minor' => (int) round(((float) ($data['base_salary'] ?? 0)) * 100),
                'stipend_minor' => (int) round(((float) ($data['stipend'] ?? 0)) * 100),
                'payment_mode' => $data['payment_mode'] ?? 'BANK',
                'bank_name' => $data['bank_name'] ?? null,
                'bank_account_title' => $data['bank_account_title'] ?? null,
                'bank_account_number' => $data['bank_account_number'] ?? null,
                'iban' => $data['iban'] ?? null,
                'tax_exempt' => (bool) ($data['tax_exempt'] ?? false),
                'eobi_enabled' => (bool) ($data['eobi_enabled'] ?? false),
                'pf_enabled' => (bool) ($data['pf_enabled'] ?? false),
                'pf_employee_percent' => (float) ($data['pf_employee_percent'] ?? 0),
                'pf_employer_percent' => (float) ($data['pf_employer_percent'] ?? 0),
                'is_active' => in_array($status, ['ACTIVE', 'PROBATION'], true),
            ]);

            HrEmployeeStatusLog::create([
                'employee_id' => $employee->id,
                'from_status' => null,
                'to_status' => $status,
                'effective_date' => $employee->joining_date?->toDateString() ?? now()->toDateString(),
                'reason' => 'Employee onboarded',
                'changed_by' => $request->user()->id,
            ]);

            return $employee;
        });

        return $this->ok($employee->load(['department', 'designationRef', 'location', 'shift']), 'Employee created.', 201);
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $data = $this->validateEmployee($request, $employee);

        DB::transaction(function () use ($data, $employee, $request) {
            $designationTitle = $data['designation'] ?? $employee->designation;
            if (! empty($data['designation_id'])) {
                $designationTitle = HrDesignation::find($data['designation_id'])?->title ?? $designationTitle;
            }

            $oldStatus = $employee->status;
            $newStatus = $data['status'] ?? $employee->status;

            $userId = array_key_exists('user_id', $data) ? $data['user_id'] : $employee->user_id;
            if (! $userId && ! empty($data['create_portal_account'])) {
                $userId = $this->createPortalUser($data, $request->user());
            }

            $employee->update([
                'user_id' => $userId,
                'employee_code' => strtoupper(trim($data['employee_code'])),
                'name' => trim($data['name']),
                'father_or_spouse_name' => $data['father_or_spouse_name'] ?? null,
                'cnic' => $data['cnic'] ?? null,
                'cnic_expiry_date' => $data['cnic_expiry_date'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'marital_status' => $data['marital_status'] ?? null,
                'blood_group' => $data['blood_group'] ?? null,
                'email' => $data['email'] ?? null,
                'personal_email' => $data['personal_email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
                'address' => $data['address'] ?? null,
                'designation' => $designationTitle,
                'department_id' => $data['department_id'] ?? null,
                'designation_id' => $data['designation_id'] ?? null,
                'location_id' => $data['location_id'] ?? null,
                'shift_id' => $data['shift_id'] ?? null,
                'reporting_manager_id' => ($data['reporting_manager_id'] ?? null) == $employee->id ? null : ($data['reporting_manager_id'] ?? null),
                'biometric_code' => $data['biometric_code'] ?? null,
                'employment_type' => $data['employment_type'] ?? $employee->employment_type,
                'joining_date' => $data['joining_date'] ?? $employee->joining_date,
                'probation_end_date' => $data['probation_end_date'] ?? null,
                'confirmation_date' => $data['confirmation_date'] ?? null,
                'contract_end_date' => $data['contract_end_date'] ?? null,
                'exit_date' => $data['exit_date'] ?? null,
                'status' => $newStatus,
                'status_changed_at' => $oldStatus !== $newStatus ? now()->toDateString() : $employee->status_changed_at,
                'base_salary_minor' => isset($data['base_salary']) ? (int) round(((float) $data['base_salary']) * 100) : $employee->base_salary_minor,
                'stipend_minor' => isset($data['stipend']) ? (int) round(((float) $data['stipend']) * 100) : $employee->stipend_minor,
                'payment_mode' => $data['payment_mode'] ?? $employee->payment_mode,
                'bank_name' => $data['bank_name'] ?? null,
                'bank_account_title' => $data['bank_account_title'] ?? null,
                'bank_account_number' => $data['bank_account_number'] ?? null,
                'iban' => $data['iban'] ?? null,
                'tax_exempt' => (bool) ($data['tax_exempt'] ?? false),
                'eobi_enabled' => (bool) ($data['eobi_enabled'] ?? false),
                'pf_enabled' => (bool) ($data['pf_enabled'] ?? false),
                'pf_employee_percent' => (float) ($data['pf_employee_percent'] ?? 0),
                'pf_employer_percent' => (float) ($data['pf_employer_percent'] ?? 0),
                'is_active' => in_array($newStatus, ['ACTIVE', 'PROBATION'], true),
            ]);

            if ($oldStatus !== $newStatus) {
                HrEmployeeStatusLog::create([
                    'employee_id' => $employee->id,
                    'from_status' => $oldStatus,
                    'to_status' => $newStatus,
                    'effective_date' => now()->toDateString(),
                    'reason' => $data['status_reason'] ?? 'Profile status updated',
                    'changed_by' => $request->user()->id,
                ]);
            }
        });

        return $this->ok($employee->fresh(['department', 'designationRef', 'location', 'shift', 'reportingManager:id,employee_code,name']), 'Employee updated.');
    }

    public function changeStatus(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:ACTIVE,PROBATION,SUSPENDED,RESIGNED,TERMINATED'],
            'effective_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $oldStatus = $employee->status;

        DB::transaction(function () use ($employee, $data, $oldStatus, $request) {
            $updates = [
                'status' => $data['status'],
                'status_changed_at' => $data['effective_date'],
                'is_active' => in_array($data['status'], ['ACTIVE', 'PROBATION'], true),
            ];

            if ($data['status'] === 'ACTIVE' && $oldStatus === 'PROBATION') {
                $updates['confirmation_date'] = $data['effective_date'];
                $updates['employment_type'] = 'PERMANENT';
            }
            if (in_array($data['status'], ['RESIGNED', 'TERMINATED'], true)) {
                $updates['exit_date'] = $data['effective_date'];
            }

            $employee->update($updates);

            HrEmployeeStatusLog::create([
                'employee_id' => $employee->id,
                'from_status' => $oldStatus,
                'to_status' => $data['status'],
                'effective_date' => $data['effective_date'],
                'reason' => $data['reason'],
                'changed_by' => $request->user()->id,
            ]);
        });

        return $this->ok($employee->fresh(['statusLogs.actor:id,name']), 'Employee status updated.');
    }

    public function uploadPhoto(Request $request, Employee $employee): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $companyId = app(CompanyContext::class)->requireId();
        $path = $request->file('photo')->store("hr-photos/company-{$companyId}", 'public');

        if ($employee->photo_path) {
            Storage::disk('public')->delete($employee->photo_path);
        }

        $employee->update(['photo_path' => $path]);

        return $this->ok(['photo_path' => $path, 'photo_url' => $employee->fresh()->photo_url], 'Employee photo uploaded.');
    }

    // --- Qualifications ---
    public function storeQualification(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'degree' => ['required', 'string', 'max:120'],
            'institution' => ['required', 'string', 'max:180'],
            'major' => ['nullable', 'string', 'max:120'],
            'passing_year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            'grade_or_cgpa' => ['nullable', 'string', 'max:30'],
        ]);

        $qualification = $employee->qualifications()->create($data);

        return $this->ok($qualification, 'Qualification added.', 201);
    }

    public function destroyQualification(Employee $employee, HrEmployeeQualification $qualification): JsonResponse
    {
        abort_unless($qualification->employee_id === $employee->id, 404);
        $qualification->delete();

        return $this->ok(null, 'Qualification removed.');
    }

    // --- Experiences ---
    public function storeExperience(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'organization' => ['required', 'string', 'max:180'],
            'job_title' => ['required', 'string', 'max:120'],
            'from_date' => ['required', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'reason_for_leaving' => ['nullable', 'string', 'max:255'],
        ]);

        $experience = $employee->experiences()->create($data);

        return $this->ok($experience, 'Work experience added.', 201);
    }

    public function destroyExperience(Employee $employee, HrEmployeeExperience $experience): JsonResponse
    {
        abort_unless($experience->employee_id === $employee->id, 404);
        $experience->delete();

        return $this->ok(null, 'Work experience removed.');
    }

    // --- Documents ---
    public function uploadDocument(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'document_type' => ['required', 'in:CNIC,CONTRACT,DEGREE,OFFER_LETTER,EXPERIENCE,WARNING,OTHER'],
            'title' => ['required', 'string', 'max:150'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:5120'],
            'issued_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
        ]);

        $companyId = app(CompanyContext::class)->requireId();
        $file = $request->file('file');
        $path = $file->store("hr-documents/company-{$companyId}", 'local');

        $document = $employee->documents()->create([
            'document_type' => $data['document_type'],
            'title' => $data['title'],
            'file_path' => $path,
            'original_filename' => $file->getClientOriginalName(),
            'issued_date' => $data['issued_date'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
            'uploaded_by' => $request->user()->id,
        ]);

        return $this->ok($document->load('uploader:id,name'), 'Document uploaded.', 201);
    }

    public function destroyDocument(Employee $employee, HrEmployeeDocument $document): JsonResponse
    {
        abort_unless($document->employee_id === $employee->id, 404);
        if ($document->file_path) {
            Storage::disk('local')->delete($document->file_path);
            Storage::disk('public')->delete($document->file_path);
        }
        $document->delete();

        return $this->ok(null, 'Document deleted.');
    }

    public function downloadDocument(Request $request, int $documentId)
    {
        abort_unless($request->hasValidSignature(), 403, 'Invalid or expired document link.');
        $document = HrEmployeeDocument::withoutGlobalScopes()->findOrFail($documentId);
        abort_unless($document->file_path, 404);

        $disk = Storage::disk('local')->exists($document->file_path)
            ? 'local'
            : (Storage::disk('public')->exists($document->file_path) ? 'public' : null);
        abort_unless($disk !== null, 404);

        return Storage::disk($disk)->response($document->file_path, $document->original_filename ?: basename($document->file_path));
    }

    // --- Employment Certificate PDF ---
    public function certificatePdf(Request $request, Employee $employee, HrCertificatePdfService $pdfService): Response
    {
        $includeSalary = filter_var($request->query('include_salary', false), FILTER_VALIDATE_BOOL);
        $content = $pdfService->employmentCertificate($employee, $includeSalary);

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="employment-certificate-'.$employee->employee_code.'.pdf"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    // --- Employee Self-Service Profile ---
    public function essProfile(Request $request): JsonResponse
    {
        $employee = Employee::with([
            'department.hod:id,employee_code,name',
            'designationRef',
            'location',
            'shift',
            'reportingManager:id,employee_code,name,designation',
            'qualifications',
            'experiences',
            'documents',
            'loans',
            'payrollItems.payrollRun',
            'salaryRevisions' => fn ($q) => $q->with('approver:id,name')->limit(20),
        ])->where('user_id', $request->user()->id)->first();

        if (! $employee) {
            return response()->json([
                'success' => false,
                'message' => 'No employee profile is linked to your user account yet.',
            ], 404);
        }

        return $this->ok($employee);
    }

    private function validateEmployee(Request $request, ?Employee $employee = null): array
    {
        $codeRule = TenantRule::unique('employees', 'employee_code');
        if ($employee) {
            $codeRule = $codeRule->ignore($employee->id);
        }

        return $request->validate([
            'employee_code' => ['required', 'string', 'max:40', $codeRule],
            'name' => ['required', 'string', 'max:150'],
            'father_or_spouse_name' => ['nullable', 'string', 'max:150'],
            'cnic' => ['nullable', 'string', 'max:30'],
            'cnic_expiry_date' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date'],
            'gender' => ['nullable', 'in:MALE,FEMALE,OTHER'],
            'marital_status' => ['nullable', 'in:SINGLE,MARRIED,DIVORCED,WIDOWED'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'email' => ['nullable', 'email', 'max:150'],
            'personal_email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'emergency_contact_name' => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'designation' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'designation_id' => ['nullable', 'integer', TenantRule::exists('hr_designations')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'shift_id' => ['nullable', 'integer', TenantRule::exists('hr_shifts')],
            'reporting_manager_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'biometric_code' => ['nullable', 'string', 'max:40'],
            'employment_type' => ['nullable', 'in:PERMANENT,CONTRACT,PROBATION,INTERN'],
            'joining_date' => ['nullable', 'date'],
            'probation_end_date' => ['nullable', 'date'],
            'confirmation_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date'],
            'exit_date' => ['nullable', 'date'],
            'status' => ['nullable', 'in:ACTIVE,PROBATION,SUSPENDED,RESIGNED,TERMINATED'],
            'status_reason' => ['nullable', 'string', 'max:255'],
            'base_salary' => ['nullable', 'numeric', 'min:0'],
            'stipend' => ['nullable', 'numeric', 'min:0'],
            'payment_mode' => ['nullable', 'in:BANK,CASH'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_title' => ['nullable', 'string', 'max:150'],
            'bank_account_number' => ['nullable', 'string', 'max:60'],
            'iban' => ['nullable', 'string', 'max:40'],
            'tax_exempt' => ['sometimes', 'boolean'],
            'eobi_enabled' => ['sometimes', 'boolean'],
            'pf_enabled' => ['sometimes', 'boolean'],
            'pf_employee_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'pf_employer_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'user_id' => [
                'nullable',
                'integer',
                function (string $attr, $value, \Closure $fail) use ($request): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $companyId = app(CompanyContext::class)->requireId();
                    $target = User::find((int) $value);
                    if (! $target || $target->group_id !== $request->user()->group_id) {
                        $fail('Selected user does not belong to your organization.');

                        return;
                    }
                    if (! $request->user()->is_group_admin && ($target->is_group_admin || $target->hasRole('Administrator'))) {
                        $fail('You cannot link an Administrator user account.');

                        return;
                    }
                    if (! $target->is_group_admin && ! $target->companies()->where('companies.id', $companyId)->exists()) {
                        $fail('Selected user is not assigned to the active company.');
                    }
                },
            ],
            'create_portal_account' => ['sometimes', 'boolean'],
            'portal_password' => ['nullable', 'string', 'min:8', 'max:100'],
        ]);
    }

    private function createPortalUser(array $data, User $actor): ?int
    {
        if (empty($data['email']) || empty($data['portal_password'])) {
            return null;
        }

        $company = app(CompanyContext::class)->company();
        $email = strtolower(trim($data['email']));
        $existing = User::where('email', $email)->first();

        if ($existing) {
            if ($existing->group_id !== $actor->group_id) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'email' => ['This email address is already registered to another organization.'],
                ]);
            }
            if (! $actor->is_group_admin && ($existing->is_group_admin || $existing->hasRole('Administrator'))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'email' => ['Cannot attach an existing Administrator account as an employee portal user.'],
                ]);
            }
            $user = $existing;
        } else {
            $user = User::create([
                'email' => $email,
                'group_id' => $actor->group_id,
                'name' => trim($data['name']),
                'password' => $data['portal_password'],
                'is_group_admin' => false,
                'is_active' => true,
            ]);
        }

        if ($company) {
            $user->companies()->syncWithoutDetaching([$company->id]);
        }

        $employeeRole = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);
        if (! $user->hasAnyRole(['Administrator', 'Manager', 'Operator', 'Employee'])) {
            $user->assignRole($employeeRole);
        }

        return $user->id;
    }

    private function ok($data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
