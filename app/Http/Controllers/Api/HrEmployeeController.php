<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{
    Employee,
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
            'suspended' => $employees->where('status', 'SUSPENDED')->count(),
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

        // Expiring CNICs + Uploaded Documents (next 45 days or already expired for active staff)
        $expiringAlerts = collect();

        foreach ($activeEmployees as $emp) {
            if ($emp->cnic_expiry_date && $emp->cnic_expiry_date->lte($in45Days)) {
                $daysLeft = (int) $today->diffInDays($emp->cnic_expiry_date, false);
                $expiringAlerts->push([
                    'category' => 'CNIC',
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->name,
                    'title' => 'CNIC Expiry ('.$emp->cnic.')',
                    'due_date' => $emp->cnic_expiry_date->toDateString(),
                    'days_left' => $daysLeft,
                    'severity' => $daysLeft < 0 ? 'EXPIRED' : ($daysLeft <= 15 ? 'CRITICAL' : 'WARNING'),
                ]);
            }
            if ($emp->status === 'PROBATION' && $emp->probation_end_date && $emp->probation_end_date->lte($in30Days)) {
                $daysLeft = (int) $today->diffInDays($emp->probation_end_date, false);
                $expiringAlerts->push([
                    'category' => 'PROBATION',
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->name,
                    'title' => 'Probation Confirmation Due',
                    'due_date' => $emp->probation_end_date->toDateString(),
                    'days_left' => $daysLeft,
                    'severity' => $daysLeft <= 7 ? 'CRITICAL' : 'WARNING',
                ]);
            }
            if ($emp->contract_end_date && $emp->contract_end_date->lte($in45Days)) {
                $daysLeft = (int) $today->diffInDays($emp->contract_end_date, false);
                $expiringAlerts->push([
                    'category' => 'CONTRACT',
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->name,
                    'title' => 'Employment Contract Expiry',
                    'due_date' => $emp->contract_end_date->toDateString(),
                    'days_left' => $daysLeft,
                    'severity' => $daysLeft <= 15 ? 'CRITICAL' : 'WARNING',
                ]);
            }
        }

        $expiringDocs = HrEmployeeDocument::with('employee:id,employee_code,name,status')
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
                'title' => $doc->title.' ('.$doc->document_type.')',
                'due_date' => $doc->expiry_date->toDateString(),
                'days_left' => $daysLeft,
                'severity' => $daysLeft < 0 ? 'EXPIRED' : ($daysLeft <= 15 ? 'CRITICAL' : 'WARNING'),
            ]);
        }

        $recentHires = Employee::with(['department:id,code,name', 'designationRef:id,title', 'location:id,code,name'])
            ->orderByDesc('joining_date')
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        return $this->ok([
            'summary' => [
                ...$statusCounts,
                'active_headcount' => $activeEmployees->count(),
                'monthly_payroll_minor' => $monthlyPayrollMinor,
                'departments_count' => $departments->count(),
                'alerts_count' => $expiringAlerts->count(),
                'ess_enabled_count' => $activeEmployees->whereNotNull('user_id')->count(),
            ],
            'departments' => $departments,
            'employment_types' => $employmentTypes,
            'gender_breakdown' => $genderBreakdown,
            'alerts' => $expiringAlerts->sortBy('days_left')->values(),
            'recent_hires' => $recentHires,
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
        if ($locationId = $request->query('location_id')) {
            $query->where('location_id', $locationId);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($empType = $request->query('employment_type')) {
            $query->where('employment_type', $empType);
        }

        $perPage = min(100, max(10, (int) $request->query('per_page', 25)));
        $paginator = $query->orderBy('employee_code')->paginate($perPage);

        return $this->ok($paginator);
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
        $path = $file->store("hr-documents/company-{$companyId}", 'public');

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
            Storage::disk('public')->delete($document->file_path);
        }
        $document->delete();

        return $this->ok(null, 'Document deleted.');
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
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('group_id', $request->user()->group_id)],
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
        $user = User::firstOrCreate(
            ['email' => strtolower(trim($data['email']))],
            [
                'group_id' => $actor->group_id,
                'name' => trim($data['name']),
                'password' => $data['portal_password'],
                'is_group_admin' => false,
                'is_active' => true,
            ]
        );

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
