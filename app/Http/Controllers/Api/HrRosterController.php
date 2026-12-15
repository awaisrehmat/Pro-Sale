<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\AttendanceEngineService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrGracePeriod, HrRoster, HrRosterEnrollment, HrShift};
use App\Support\TenantRule;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;

class HrRosterController extends Controller
{
    public function index(): JsonResponse
    {
        $this->ensureDefaultRosters();

        $rosters = HrRoster::with('defaultShift:id,code,name,start_time,end_time')
            ->withCount('activeEnrollments')
            ->orderBy('code')
            ->get();

        return $this->ok($rosters);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateRoster($request);

        $roster = HrRoster::create([
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'default_shift_id' => $data['default_shift_id'] ?? null,
            'weekly_schedule' => $this->normalizeSchedule($data['weekly_schedule']),
            'grace_in_minutes' => $data['grace_in_minutes'] ?? 15,
            'grace_out_minutes' => $data['grace_out_minutes'] ?? 10,
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($roster->load('defaultShift:id,code,name')->loadCount('activeEnrollments'), 'Shift roster created.', 201);
    }

    public function update(Request $request, HrRoster $roster): JsonResponse
    {
        $data = $this->validateRoster($request, $roster);

        $roster->update([
            'code' => strtoupper(trim($data['code'])),
            'name' => trim($data['name']),
            'default_shift_id' => $data['default_shift_id'] ?? null,
            'weekly_schedule' => $this->normalizeSchedule($data['weekly_schedule']),
            'grace_in_minutes' => $data['grace_in_minutes'] ?? 15,
            'grace_out_minutes' => $data['grace_out_minutes'] ?? 10,
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? $roster->is_active,
        ]);

        return $this->ok($roster->fresh('defaultShift:id,code,name')->loadCount('activeEnrollments'), 'Shift roster updated.');
    }

    public function destroy(HrRoster $roster): JsonResponse
    {
        if ($roster->activeEnrollments()->exists()) {
            return response()->json(['success' => false, 'message' => 'Cannot delete a roster that currently has enrolled employees. Reassign them first.'], 422);
        }
        $roster->delete();

        return $this->ok(null, 'Shift roster deleted.');
    }

    /**
     * 3-tab Enrollment Workspace: Current Roster Employees, Unassigned (Pending), and Other Roster Employees.
     */
    public function enrollmentWorkspace(Request $request): JsonResponse
    {
        $this->ensureDefaultRosters();

        $rosters = HrRoster::withCount('activeEnrollments')->orderBy('name')->get();
        $rosterId = (int) ($request->query('roster_id') ?: ($rosters->first()?->id ?? 0));

        $empQuery = Employee::with([
            'department:id,code,name',
            'designationRef:id,title',
            'location:id,code,name',
            'activeRosterEnrollment.roster:id,code,name',
        ])->whereIn('status', ['ACTIVE', 'PROBATION']);

        if ($deptId = $request->query('department_id')) {
            $empQuery->where('department_id', $deptId);
        }
        if ($locId = $request->query('location_id')) {
            $empQuery->where('location_id', $locId);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $empQuery->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('employee_code', 'like', "%{$search}%"));
        }

        $allEmployees = $empQuery->orderBy('employee_code')->get();

        $current = [];
        $unassigned = [];
        $other = [];

        foreach ($allEmployees as $emp) {
            $active = $emp->activeRosterEnrollment;
            $row = [
                'employee_id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'photo_url' => $emp->photo_url,
                'designation' => $emp->designationRef?->title ?? $emp->designation ?? '—',
                'department' => $emp->department?->name ?? 'Unassigned',
                'location' => $emp->location?->name ?? '—',
                'enrollment_id' => $active?->id,
                'current_roster_id' => $active?->roster_id,
                'current_roster_name' => $active?->roster?->name,
                'effective_from' => $active?->effective_from?->toDateString(),
            ];

            if (! $active) {
                $unassigned[] = $row;
            } elseif ((int) $active->roster_id === $rosterId) {
                $current[] = $row;
            } else {
                $other[] = $row;
            }
        }

        return $this->ok([
            'roster_id' => $rosterId,
            'rosters' => $rosters,
            'current_assigned' => $current,
            'unassigned' => $unassigned,
            'other_assigned' => $other,
        ]);
    }

    public function bulkEnroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'roster_id' => ['required', 'integer', TenantRule::exists('hr_rosters')],
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', TenantRule::exists('employees')],
            'effective_from' => ['nullable', 'date'],
        ]);

        $effectiveFrom = $data['effective_from'] ?? now()->toDateString();
        $actorId = $request->user()->id;

        DB::transaction(function () use ($data, $effectiveFrom, $actorId) {
            foreach ($data['employee_ids'] as $empId) {
                HrRosterEnrollment::where('employee_id', $empId)
                    ->where('is_active', true)
                    ->update([
                        'is_active' => false,
                        'effective_to' => now()->subDay()->toDateString(),
                    ]);

                HrRosterEnrollment::create([
                    'roster_id' => $data['roster_id'],
                    'employee_id' => $empId,
                    'effective_from' => $effectiveFrom,
                    'is_active' => true,
                    'assigned_by' => $actorId,
                ]);
            }
        });

        return $this->ok(['enrolled_count' => count($data['employee_ids'])], count($data['employee_ids']).' employee(s) enrolled in roster.');
    }

    public function unenroll(HrRosterEnrollment $enrollment): JsonResponse
    {
        $enrollment->update([
            'is_active' => false,
            'effective_to' => now()->toDateString(),
        ]);

        return $this->ok(null, 'Employee removed from roster.');
    }

    // --- Grace Periods (SAG-ERP Grace Period Management) ---
    public function gracePeriods(Request $request, AttendanceEngineService $engine): JsonResponse
    {
        $year = (int) ($request->query('year') ?: now()->format('Y'));
        $month = (int) ($request->query('month') ?: now()->format('n'));

        $empQuery = Employee::with(['department:id,code,name', 'designationRef:id,title', 'location:id,code,name'])
            ->whereIn('status', ['ACTIVE', 'PROBATION']);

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

        $employees = $empQuery->orderBy('employee_code')->get();
        $rows = [];

        foreach ($employees as $emp) {
            $gp = $engine->ensureGracePeriod($emp, $year, $month);
            $rows[] = [
                'id' => $gp->id,
                'employee_id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'photo_url' => $emp->photo_url,
                'designation' => $emp->designationRef?->title ?? $emp->designation ?? '—',
                'department' => $emp->department?->name ?? 'Unassigned',
                'location' => $emp->location?->name ?? '—',
                'year' => $year,
                'month' => $month,
                'total_minutes' => $gp->total_minutes,
                'used_minutes' => $gp->used_minutes,
                'remaining_minutes' => $gp->remaining_minutes,
            ];
        }

        return $this->ok(['year' => $year, 'month' => $month, 'rows' => $rows]);
    }

    public function updateGracePeriod(Request $request, HrGracePeriod $gracePeriod): JsonResponse
    {
        $data = $request->validate([
            'total_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'used_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ]);

        $used = array_key_exists('used_minutes', $data) && $data['used_minutes'] !== null
            ? (int) $data['used_minutes']
            : $gracePeriod->used_minutes;

        $gracePeriod->update([
            'total_minutes' => $data['total_minutes'],
            'used_minutes' => $used,
            'remaining_minutes' => max(0, $data['total_minutes'] - $used),
            'updated_by' => $request->user()->id,
        ]);

        return $this->ok($gracePeriod->fresh(), 'Grace period updated.');
    }

    public function bulkUpdateGracePeriods(Request $request, AttendanceEngineService $engine): JsonResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'total_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'designation_id' => ['nullable', 'integer', TenantRule::exists('hr_designations')],
        ]);

        $employees = Employee::whereIn('status', ['ACTIVE', 'PROBATION'])
            ->when($data['department_id'] ?? null, fn ($q, $id) => $q->where('department_id', $id))
            ->when($data['location_id'] ?? null, fn ($q, $id) => $q->where('location_id', $id))
            ->when($data['designation_id'] ?? null, fn ($q, $id) => $q->where('designation_id', $id))
            ->get();

        DB::transaction(function () use ($employees, $data, $engine, $request) {
            foreach ($employees as $emp) {
                $gp = $engine->ensureGracePeriod($emp, $data['year'], $data['month']);
                $gp->update([
                    'total_minutes' => $data['total_minutes'],
                    'remaining_minutes' => max(0, $data['total_minutes'] - $gp->used_minutes),
                    'updated_by' => $request->user()->id,
                ]);
            }
        });

        return $this->ok(['updated_count' => $employees->count()], 'Overall grace period updated for '.$employees->count().' employee(s).');
    }

    private function validateRoster(Request $request, ?HrRoster $roster = null): array
    {
        $codeRule = TenantRule::unique('hr_rosters', 'code');
        $nameRule = TenantRule::unique('hr_rosters', 'name');
        if ($roster) {
            $codeRule = $codeRule->ignore($roster->id);
            $nameRule = $nameRule->ignore($roster->id);
        }

        return $request->validate([
            'code' => ['required', 'string', 'max:30', $codeRule],
            'name' => ['required', 'string', 'max:120', $nameRule],
            'default_shift_id' => ['nullable', 'integer', TenantRule::exists('hr_shifts')],
            'weekly_schedule' => ['required', 'array'],
            'grace_in_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'grace_out_minutes' => ['nullable', 'integer', 'min:0', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function normalizeSchedule(array $schedule): array
    {
        $out = [];
        foreach (['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as $day) {
            $slot = $schedule[$day] ?? ['off' => $day === 'sun', 'start' => '09:00', 'end' => '18:00'];
            $off = (bool) ($slot['off'] ?? false);
            $out[$day] = [
                'off' => $off,
                'start' => $off ? null : ($slot['start'] ?? '09:00'),
                'end' => $off ? null : ($slot['end'] ?? '18:00'),
            ];
        }

        return $out;
    }

    private function ensureDefaultRosters(): void
    {
        if (HrRoster::exists()) {
            return;
        }
        $genShift = HrShift::where('code', 'GEN')->first();
        $whShift = HrShift::where('code', 'WH-DAY')->first();

        HrRoster::create([
            'code' => 'RST-OFFICE',
            'name' => 'Head Office Standard (Mon–Fri)',
            'default_shift_id' => $genShift?->id,
            'weekly_schedule' => [
                'mon' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                'tue' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                'wed' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                'thu' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                'fri' => ['off' => false, 'start' => '09:00', 'end' => '18:00'],
                'sat' => ['off' => true, 'start' => null, 'end' => null],
                'sun' => ['off' => true, 'start' => null, 'end' => null],
            ],
            'grace_in_minutes' => 15,
            'grace_out_minutes' => 10,
            'description' => 'Standard 5-day corporate office roster',
            'is_active' => true,
        ]);

        HrRoster::create([
            'code' => 'RST-OPS',
            'name' => 'Operations & Warehouse (Mon–Sat)',
            'default_shift_id' => $whShift?->id ?? $genShift?->id,
            'weekly_schedule' => [
                'mon' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                'tue' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                'wed' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                'thu' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                'fri' => ['off' => false, 'start' => '08:00', 'end' => '17:00'],
                'sat' => ['off' => false, 'start' => '08:00', 'end' => '14:00'],
                'sun' => ['off' => true, 'start' => null, 'end' => null],
            ],
            'grace_in_minutes' => 10,
            'grace_out_minutes' => 10,
            'description' => '6-day warehouse & field operations roster (half-day Saturday)',
            'is_active' => true,
        ]);
    }

    private function ok($data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
