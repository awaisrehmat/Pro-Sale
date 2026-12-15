<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\AttendanceEngineService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrAttendanceRecord, HrBiometricDevice, HrTimeAdjustment};
use App\Support\TenantRule;
use Carbon\Carbon;
use Illuminate\Http\{JsonResponse, Request};

class HrAttendanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $fromDate = $request->query('from_date') ?: now()->startOfMonth()->toDateString();
        $toDate = $request->query('to_date') ?: now()->toDateString();

        $baseQuery = HrAttendanceRecord::query()
            ->whereDate('attendance_date', '>=', $fromDate)
            ->whereDate('attendance_date', '<=', $toDate);

        if ($empId = $request->query('employee_id')) {
            $baseQuery->where('employee_id', $empId);
        }
        if ($deptId = $request->query('department_id')) {
            $baseQuery->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($desigId = $request->query('designation_id')) {
            $baseQuery->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $baseQuery->whereHas('employee', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('employee_code', 'like', "%{$search}%"));
        }

        // Compute status summary across the filtered date/department slice (before status chip filter)
        $statsRow = (clone $baseQuery)->selectRaw("
            COUNT(*) as total_count,
            SUM(CASE WHEN status = 'P' THEN 1 ELSE 0 END) as present_count,
            SUM(CASE WHEN status = 'L' THEN 1 ELSE 0 END) as late_count,
            SUM(CASE WHEN status = 'A' THEN 1 ELSE 0 END) as absent_count,
            SUM(CASE WHEN status = 'LE' THEN 1 ELSE 0 END) as leave_count,
            SUM(CASE WHEN status = 'H' THEN 1 ELSE 0 END) as holiday_count,
            SUM(CASE WHEN status = 'WO' THEN 1 ELSE 0 END) as weekly_off_count,
            SUM(CASE WHEN status = 'E' THEN 1 ELSE 0 END) as exempted_count,
            SUM(CASE WHEN status = 'HD' THEN 1 ELSE 0 END) as half_day_count
        ")->first();

        $listQuery = (clone $baseQuery)->with([
            'employee:id,employee_code,name,photo_path,department_id,designation_id,designation,biometric_code',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'roster:id,code,name',
            'shift:id,code,name',
        ]);

        if ($status = $request->query('status')) {
            if ($status !== 'ALL') {
                $listQuery->where('status', $status);
            }
        }

        $perPage = min(100, max(10, (int) $request->query('per_page', 30)));
        $paginator = $listQuery->orderByDesc('attendance_date')->orderBy('employee_id')->paginate($perPage);

        $payload = $paginator->toArray();
        $payload['summary'] = [
            'total' => (int) ($statsRow->total_count ?? 0),
            'present' => (int) ($statsRow->present_count ?? 0),
            'late' => (int) ($statsRow->late_count ?? 0),
            'absent' => (int) ($statsRow->absent_count ?? 0),
            'leave' => (int) ($statsRow->leave_count ?? 0),
            'holiday' => (int) ($statsRow->holiday_count ?? 0),
            'weekly_off' => (int) ($statsRow->weekly_off_count ?? 0),
            'exempted' => (int) ($statsRow->exempted_count ?? 0),
            'half_day' => (int) ($statsRow->half_day_count ?? 0),
        ];
        $payload['from_date'] = $fromDate;
        $payload['to_date'] = $toDate;

        return $this->ok($payload);
    }

    public function mark(Request $request, AttendanceEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'attendance_date' => ['required', 'date'],
            'check_in' => ['nullable', 'date_format:H:i'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'status' => ['nullable', 'in:P,L,A,LE,H,WO,E,HD'],
            'remarks' => ['nullable', 'string', 'max:255'],
            'force_overwrite_leave' => ['sometimes', 'boolean'],
        ]);

        $employee = Employee::with('shift')->findOrFail($data['employee_id']);
        $dateStr = Carbon::parse($data['attendance_date'])->toDateString();

        $checkIn = ! empty($data['check_in']) ? Carbon::parse($dateStr.' '.$data['check_in']) : null;
        $checkOut = ! empty($data['check_out']) ? Carbon::parse($dateStr.' '.$data['check_out']) : null;
        if ($checkIn && $checkOut && $checkOut->lt($checkIn)) {
            $checkOut->addDay();
        }

        $record = $engine->recordAttendance(
            $employee,
            Carbon::parse($dateStr),
            $checkIn,
            $checkOut,
            'MANUAL',
            $data['status'] ?? null,
            $data['remarks'] ?? null,
            $request->user()->id,
            (bool) ($data['force_overwrite_leave'] ?? false)
        );

        return $this->ok($record->load(['employee:id,employee_code,name', 'roster:id,code,name']), 'Attendance saved.');
    }

    public function generateSheet(Request $request, AttendanceEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
        ]);

        $from = Carbon::parse($data['from_date']);
        $to = Carbon::parse($data['to_date']);
        if ($from->diffInDays($to) > 31) {
            return response()->json(['success' => false, 'message' => 'Date range cannot exceed 31 days per sheet generation.'], 422);
        }

        $result = $engine->generateDailySheet($from, $to, $data['department_id'] ?? null, $request->user()->id);

        return $this->ok($result, "Generated {$result['created']} attendance record(s).");
    }

    public function importCsv(Request $request, AttendanceEngineService $engine): JsonResponse
    {
        $request->validate([
            'file' => ['nullable', 'file', 'mimes:csv,txt', 'max:5120'],
            'csv_text' => ['nullable', 'string'],
        ]);

        $content = $request->hasFile('file')
            ? (string) file_get_contents($request->file('file')->getRealPath())
            : (string) $request->input('csv_text', '');

        if (trim($content) === '') {
            return response()->json(['success' => false, 'message' => 'Upload a CSV file or paste punch rows first.'], 422);
        }

        $result = $engine->importCsvPunches($content, $request->user()->id);

        return $this->ok($result, "Imported {$result['punches_imported']} punch(es) and recalculated {$result['days_recalculated']} day(s).");
    }

    public function syncBioTime(Request $request, AttendanceEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer', TenantRule::exists('hr_biometric_devices')],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
        ]);

        $device = HrBiometricDevice::findOrFail($data['device_id']);
        $result = $engine->syncBioTimeDevice(
            $device,
            Carbon::parse($data['from_date']),
            Carbon::parse($data['to_date']),
            $request->user()->id
        );

        return $this->ok($result, "Synced {$result['punches_imported']} punch(es) from {$device->name}.");
    }

    // --- Time Adjustments (2-Stage Manager -> HR) ---
    public function timeAdjustments(Request $request): JsonResponse
    {
        $query = HrTimeAdjustment::with([
            'employee:id,employee_code,name,photo_path,department_id,designation_id,designation',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'manager:id,name',
            'hrActor:id,name',
        ]);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->whereHas('employee', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('employee_code', 'like', "%{$search}%"));
        }
        if ($status = $request->query('hr_status')) {
            $query->where('hr_status', $status);
        }

        return $this->ok($query->latest('id')->paginate(25));
    }

    public function storeTimeAdjustment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'attendance_date' => ['required', 'date'],
            'adjustment_type' => ['required', 'in:CHECK_IN,CHECK_OUT,BOTH'],
            'requested_check_in' => ['nullable', 'date_format:H:i'],
            'requested_check_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        if (empty($data['requested_check_in']) && empty($data['requested_check_out'])) {
            return response()->json(['success' => false, 'message' => 'Provide at least Check-In or Check-Out time.'], 422);
        }

        $adjustment = HrTimeAdjustment::create([
            ...$data,
            'manager_status' => 'PENDING',
            'hr_status' => 'PENDING',
            'requested_by' => $request->user()->id,
        ]);

        return $this->ok($adjustment->load('employee:id,employee_code,name'), 'Time adjustment request submitted.', 201);
    }

    public function decideTimeAdjustment(Request $request, HrTimeAdjustment $adjustment, AttendanceEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'stage' => ['required', 'in:MANAGER,HR'],
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $engine->decideTimeAdjustment(
            $adjustment,
            $data['stage'],
            $data['decision'],
            $data['remarks'] ?? null,
            $request->user()->id
        );

        return $this->ok($updated, "Time adjustment {$data['decision']} at {$data['stage']} stage.");
    }

    // --- Overtime Queue & Approval ---
    public function overtime(Request $request): JsonResponse
    {
        $year = (int) ($request->query('year') ?: now()->format('Y'));
        $month = (int) ($request->query('month') ?: now()->format('n'));
        $from = Carbon::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
        $to = Carbon::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        $query = HrAttendanceRecord::with([
            'employee:id,employee_code,name,photo_path,department_id,designation_id,designation',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'overtimeDecider:id,name',
        ])
            ->where('overtime_minutes', '>', 0)
            ->whereDate('attendance_date', '>=', $from)
            ->whereDate('attendance_date', '<=', $to);

        if ($deptId = $request->query('department_id')) {
            $query->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($otStatus = $request->query('overtime_status')) {
            $query->where('overtime_status', $otStatus);
        }

        $records = $query->orderByDesc('attendance_date')->get();

        return $this->ok([
            'year' => $year,
            'month' => $month,
            'summary' => [
                'records_count' => $records->count(),
                'pending_count' => $records->where('overtime_status', 'PENDING')->count(),
                'total_logged_minutes' => (int) $records->sum('overtime_minutes'),
                'total_approved_minutes' => (int) $records->where('overtime_status', 'APPROVED')->sum('overtime_approved_minutes'),
            ],
            'records' => $records,
        ]);
    }

    public function decideOvertime(Request $request, HrAttendanceRecord $record): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'approved_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ]);

        $approvedMins = $data['decision'] === 'APPROVED'
            ? (int) ($data['approved_minutes'] ?? $record->overtime_minutes)
            : 0;

        $record->update([
            'overtime_status' => $data['decision'],
            'overtime_approved_minutes' => $approvedMins,
            'overtime_decided_by' => $request->user()->id,
            'overtime_decided_at' => now(),
        ]);

        return $this->ok($record->fresh(['employee:id,employee_code,name', 'overtimeDecider:id,name']), "Overtime {$data['decision']}.");
    }

    // --- ESS Self-Service Attendance & Time Adjustment ---
    public function essAttendance(Request $request): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->first();
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No employee profile linked to your account.'], 404);
        }

        $records = HrAttendanceRecord::with('roster:id,code,name')
            ->where('employee_id', $employee->id)
            ->orderByDesc('attendance_date')
            ->limit(45)
            ->get();

        $adjustments = HrTimeAdjustment::where('employee_id', $employee->id)->latest('id')->limit(20)->get();

        return $this->ok([
            'records' => $records,
            'adjustments' => $adjustments,
        ]);
    }

    public function essStoreTimeAdjustment(Request $request): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->first();
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No employee profile linked to your account.'], 404);
        }

        $data = $request->validate([
            'attendance_date' => ['required', 'date'],
            'adjustment_type' => ['required', 'in:CHECK_IN,CHECK_OUT,BOTH'],
            'requested_check_in' => ['nullable', 'date_format:H:i'],
            'requested_check_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $adj = HrTimeAdjustment::create([
            'employee_id' => $employee->id,
            ...$data,
            'manager_status' => 'PENDING',
            'hr_status' => 'PENDING',
            'requested_by' => $request->user()->id,
        ]);

        return $this->ok($adj, 'Your time adjustment request has been submitted.', 201);
    }

    private function ok($data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
