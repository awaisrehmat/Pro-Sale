<?php

namespace App\Domain\Hr\Services;

use App\Models\{Employee, HrLeaveBalance, HrLeaveRequest, HrLeaveType};
use App\Support\Numbers;
use Carbon\Carbon;
use Database\Seeders\HrFoundationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveEngineService
{
    public function __construct(
        private readonly AttendanceEngineService $attendanceEngine,
    ) {}

    public function ensureLeaveTypes(): void
    {
        if (HrLeaveType::doesntExist()) {
            HrFoundationSeeder::seedForActiveCompany();
        }
    }

    /**
     * Allocate annual leave quotas for active employees, respecting gender restrictions & optional carry-forward.
     */
    public function allocateAnnualBalances(int $year, ?int $departmentId = null, bool $carryForward = false): array
    {
        $this->ensureLeaveTypes();

        $leaveTypes = HrLeaveType::where('is_active', true)->get();
        $employees = Employee::whereIn('status', ['ACTIVE', 'PROBATION'])
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->get();

        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($employees, $leaveTypes, $year, $carryForward, &$created, &$updated) {
            foreach ($employees as $emp) {
                foreach ($leaveTypes as $lt) {
                    if ($lt->gender_restriction && strtoupper((string) $emp->gender) !== strtoupper($lt->gender_restriction)) {
                        continue;
                    }

                    $cfDays = 0.0;
                    if ($carryForward && $lt->allow_carry_forward && $lt->max_carry_forward > 0) {
                        $prev = HrLeaveBalance::where('employee_id', $emp->id)
                            ->where('leave_type_id', $lt->id)
                            ->where('year', $year - 1)
                            ->first();
                        if ($prev && $prev->remaining_days > 0) {
                            $cfDays = min((float) $prev->remaining_days, (float) $lt->max_carry_forward);
                        }
                    }

                    $existing = HrLeaveBalance::where('employee_id', $emp->id)
                        ->where('leave_type_id', $lt->id)
                        ->where('year', $year)
                        ->first();

                    if ($existing) {
                        $newCf = $carryForward ? $cfDays : (float) $existing->carry_forward_days;
                        $remaining = max(0.0, (float) $existing->allocated_days + $newCf - (float) $existing->used_days - (float) $existing->pending_days);
                        $existing->update([
                            'carry_forward_days' => $newCf,
                            'remaining_days' => $remaining,
                        ]);
                        $updated++;
                    } else {
                        $alloc = (float) $lt->annual_quota;
                        HrLeaveBalance::create([
                            'employee_id' => $emp->id,
                            'leave_type_id' => $lt->id,
                            'year' => $year,
                            'allocated_days' => $alloc,
                            'carry_forward_days' => $cfDays,
                            'used_days' => 0,
                            'pending_days' => 0,
                            'remaining_days' => $alloc + $cfDays,
                        ]);
                        $created++;
                    }
                }
            }
        });

        return ['employees_count' => $employees->count(), 'balances_created' => $created, 'balances_updated' => $updated];
    }

    public function assignBalance(Employee $employee, HrLeaveType $leaveType, int $year, float $allocatedDays, float $carryForwardDays = 0): HrLeaveBalance
    {
        if ($leaveType->gender_restriction && strtoupper((string) $employee->gender) !== strtoupper($leaveType->gender_restriction)) {
            throw ValidationException::withMessages([
                'leave_type_id' => "{$leaveType->name} is restricted to {$leaveType->gender_restriction} employees.",
            ]);
        }

        return DB::transaction(function () use ($employee, $leaveType, $year, $allocatedDays, $carryForwardDays) {
            $balance = HrLeaveBalance::where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            if ($balance) {
                $remaining = max(0.0, $allocatedDays + $carryForwardDays - (float) $balance->used_days - (float) $balance->pending_days);
                $balance->update([
                    'allocated_days' => $allocatedDays,
                    'carry_forward_days' => $carryForwardDays,
                    'remaining_days' => $remaining,
                ]);

                return $balance->fresh(['employee', 'leaveType']);
            }

            return HrLeaveBalance::create([
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'year' => $year,
                'allocated_days' => $allocatedDays,
                'carry_forward_days' => $carryForwardDays,
                'used_days' => 0,
                'pending_days' => 0,
                'remaining_days' => $allocatedDays + $carryForwardDays,
            ])->load(['employee', 'leaveType']);
        });
    }

    public function calculateLeaveDays(Employee $employee, HrLeaveType $leaveType, Carbon $from, Carbon $to, bool $isHalfDay): float
    {
        if ($isHalfDay) {
            if (! $from->isSameDay($to)) {
                throw ValidationException::withMessages(['to_date' => 'Half-day leave must start and end on the same date.']);
            }

            return 0.5;
        }

        // Maternity leave counts continuous calendar days (standard HR policy)
        if (strtoupper($leaveType->code) === 'ML') {
            return (float) ($from->diffInDays($to) + 1);
        }

        $workingDays = 0;
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lte($end)) {
            $sched = $this->attendanceEngine->resolveSchedule($employee, $cursor);
            if (! $sched['is_holiday'] && ! $sched['is_weekly_off']) {
                $workingDays++;
            }
            $cursor->addDay();
        }

        if ($workingDays === 0) {
            throw ValidationException::withMessages([
                'from_date' => 'The selected date range consists solely of weekly offs or public holidays.',
            ]);
        }

        return (float) $workingDays;
    }

    /**
     * Apply for leave with Gender Guard, Date Overlap Guard, and Balance Guard.
     */
    public function applyLeave(Employee $employee, HrLeaveType $leaveType, array $data, int $actorId): HrLeaveRequest
    {
        return DB::transaction(function () use ($employee, $leaveType, $data, $actorId) {
            // 1. Gender Restriction Guard (e.g. Maternity FEMALE, Paternity MALE)
            if ($leaveType->gender_restriction && strtoupper((string) $employee->gender) !== strtoupper($leaveType->gender_restriction)) {
                throw ValidationException::withMessages([
                    'leave_type_id' => "{$leaveType->name} is only eligible for {$leaveType->gender_restriction} employees.",
                ]);
            }

            $from = Carbon::parse($data['from_date'])->startOfDay();
            $to = Carbon::parse($data['to_date'])->startOfDay();
            $isHalfDay = (bool) ($data['is_half_day'] ?? false);

            // 2. Date Overlap Guard
            $overlap = HrLeaveRequest::where('employee_id', $employee->id)
                ->whereIn('status', ['PENDING', 'HOD_APPROVED', 'APPROVED'])
                ->whereDate('from_date', '<=', $to->toDateString())
                ->whereDate('to_date', '>=', $from->toDateString())
                ->exists();

            if ($overlap) {
                throw ValidationException::withMessages([
                    'from_date' => 'This employee already has a pending or approved leave overlapping these dates.',
                ]);
            }

            $totalDays = $this->calculateLeaveDays($employee, $leaveType, $from, $to, $isHalfDay);
            $year = (int) $from->format('Y');

            // 3. Balance Guard (skip hard cap only for Leave Without Pay / unpaid)
            $isUnpaid = ! $leaveType->is_paid || strtoupper($leaveType->code) === 'LWP';
            $balance = $this->ensureEmployeeTypeBalance($employee, $leaveType, $year);

            if (! $isUnpaid && (float) $balance->remaining_days < $totalDays) {
                throw ValidationException::withMessages([
                    'leave_type_id' => "Insufficient {$leaveType->name} balance. Requested: {$totalDays} day(s), Available: {$balance->remaining_days} day(s).",
                ]);
            }

            $newPending = (float) $balance->pending_days + $totalDays;
            $newRemaining = $isUnpaid
                ? 0.0
                : max(0.0, (float) $balance->allocated_days + (float) $balance->carry_forward_days - (float) $balance->used_days - $newPending);

            $balance->update([
                'pending_days' => $newPending,
                'remaining_days' => $newRemaining,
            ]);

            $request = HrLeaveRequest::create([
                'request_number' => Numbers::next('LV', $from->toDateString()),
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'is_half_day' => $isHalfDay,
                'total_days' => $totalDays,
                'reason' => trim($data['reason']),
                'attachment_path' => $data['attachment_path'] ?? null,
                'hod_status' => 'PENDING',
                'hr_status' => 'PENDING',
                'status' => 'PENDING',
                'applied_by' => $actorId,
            ]);

            return $request->load(['employee.department:id,code,name', 'leaveType']);
        });
    }

    /**
     * Two-Stage HOD -> HR Leave Approval Workflow with automatic Attendance LE sync.
     */
    public function decide(HrLeaveRequest $leave, string $stage, string $decision, ?string $remarks, int $actorId): HrLeaveRequest
    {
        return DB::transaction(function () use ($leave, $stage, $decision, $remarks, $actorId) {
            $locked = HrLeaveRequest::with(['employee.shift', 'leaveType'])->lockForUpdate()->findOrFail($leave->id);
            if (in_array($locked->status, ['APPROVED', 'REJECTED', 'CANCELLED'], true)) {
                throw ValidationException::withMessages(['status' => "Leave request {$locked->request_number} is already finalized ({$locked->status})."]);
            }

            $stage = strtoupper($stage);
            $decision = strtoupper($decision);
            $year = (int) $locked->from_date->format('Y');
            $balance = $this->ensureEmployeeTypeBalance($locked->employee, $locked->leaveType, $year);
            $isUnpaid = ! $locked->leaveType->is_paid || strtoupper($locked->leaveType->code) === 'LWP';

            if ($stage === 'HOD') {
                if ($decision === 'APPROVED') {
                    $locked->update([
                        'hod_status' => 'APPROVED',
                        'hod_by' => $actorId,
                        'hod_at' => now(),
                        'status' => 'HOD_APPROVED',
                        'decision_remarks' => $remarks ?? $locked->decision_remarks,
                    ]);
                } else {
                    $locked->update([
                        'hod_status' => 'REJECTED',
                        'hod_by' => $actorId,
                        'hod_at' => now(),
                        'hr_status' => 'REJECTED',
                        'status' => 'REJECTED',
                        'decision_remarks' => $remarks ?? $locked->decision_remarks,
                    ]);
                    $this->releasePending($balance, (float) $locked->total_days, $isUnpaid);
                }

                return $locked->fresh(['employee', 'leaveType', 'hodActor:id,name', 'hrActor:id,name']);
            }

            // HR Final Stage
            if ($decision === 'APPROVED') {
                $locked->update([
                    'hod_status' => $locked->hod_status === 'PENDING' ? 'APPROVED' : $locked->hod_status,
                    'hod_by' => $locked->hod_by ?? $actorId,
                    'hod_at' => $locked->hod_at ?? now(),
                    'hr_status' => 'APPROVED',
                    'hr_by' => $actorId,
                    'hr_at' => now(),
                    'status' => 'APPROVED',
                    'decision_remarks' => $remarks ?? $locked->decision_remarks,
                ]);

                $newPending = max(0.0, (float) $balance->pending_days - (float) $locked->total_days);
                $newUsed = (float) $balance->used_days + (float) $locked->total_days;
                $newRem = $isUnpaid ? 0.0 : max(0.0, (float) $balance->allocated_days + (float) $balance->carry_forward_days - $newUsed - $newPending);
                $balance->update([
                    'pending_days' => $newPending,
                    'used_days' => $newUsed,
                    'remaining_days' => $newRem,
                ]);

                // Automatically mark approved leave days as LE in Attendance Ledger!
                $cursor = $locked->from_date->copy()->startOfDay();
                $end = $locked->to_date->copy()->startOfDay();
                while ($cursor->lte($end)) {
                    $sched = $this->attendanceEngine->resolveSchedule($locked->employee, $cursor);
                    if (! $sched['is_holiday'] && ! $sched['is_weekly_off']) {
                        $this->attendanceEngine->recordAttendance(
                            $locked->employee,
                            $cursor->copy(),
                            null,
                            null,
                            'LEAVE',
                            'LE',
                            "{$locked->leaveType->name} ({$locked->request_number})",
                            $actorId,
                            true
                        );
                    }
                    $cursor->addDay();
                }
            } else {
                $locked->update([
                    'hr_status' => 'REJECTED',
                    'hr_by' => $actorId,
                    'hr_at' => now(),
                    'status' => 'REJECTED',
                    'decision_remarks' => $remarks ?? $locked->decision_remarks,
                ]);
                $this->releasePending($balance, (float) $locked->total_days, $isUnpaid);
            }

            return $locked->fresh(['employee', 'leaveType', 'hodActor:id,name', 'hrActor:id,name']);
        });
    }

    public function cancel(HrLeaveRequest $leave, ?string $reason, int $actorId): HrLeaveRequest
    {
        return DB::transaction(function () use ($leave, $reason) {
            $locked = HrLeaveRequest::with(['employee', 'leaveType'])->lockForUpdate()->findOrFail($leave->id);
            if (in_array($locked->status, ['REJECTED', 'CANCELLED'], true)) {
                throw ValidationException::withMessages(['status' => 'Leave request is already closed.']);
            }

            $year = (int) $locked->from_date->format('Y');
            $balance = $this->ensureEmployeeTypeBalance($locked->employee, $locked->leaveType, $year);
            $isUnpaid = ! $locked->leaveType->is_paid || strtoupper($locked->leaveType->code) === 'LWP';

            if ($locked->status === 'APPROVED') {
                $newUsed = max(0.0, (float) $balance->used_days - (float) $locked->total_days);
                $newRem = $isUnpaid ? 0.0 : max(0.0, (float) $balance->allocated_days + (float) $balance->carry_forward_days - $newUsed - (float) $balance->pending_days);
                $balance->update(['used_days' => $newUsed, 'remaining_days' => $newRem]);

                // Remove auto-synced 'LE' attendance rows generated when this leave was approved
                \App\Models\HrAttendanceRecord::where('employee_id', $locked->employee_id)
                    ->whereDate('attendance_date', '>=', $locked->from_date->toDateString())
                    ->whereDate('attendance_date', '<=', $locked->to_date->toDateString())
                    ->where('status', 'LE')
                    ->where('source', 'LEAVE')
                    ->delete();
            } else {
                $this->releasePending($balance, (float) $locked->total_days, $isUnpaid);
            }

            $locked->update([
                'status' => 'CANCELLED',
                'decision_remarks' => $reason ?: 'Cancelled',
            ]);

            return $locked->fresh(['employee', 'leaveType']);
        });
    }

    private function ensureEmployeeTypeBalance(Employee $employee, HrLeaveType $leaveType, int $year): HrLeaveBalance
    {
        $balance = HrLeaveBalance::where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if (! $balance) {
            $alloc = (float) $leaveType->annual_quota;
            $balance = HrLeaveBalance::create([
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'year' => $year,
                'allocated_days' => $alloc,
                'carry_forward_days' => 0,
                'used_days' => 0,
                'pending_days' => 0,
                'remaining_days' => $alloc,
            ]);
        }

        return $balance;
    }

    private function releasePending(HrLeaveBalance $balance, float $days, bool $isUnpaid): void
    {
        $newPending = max(0.0, (float) $balance->pending_days - $days);
        $newRem = $isUnpaid
            ? 0.0
            : max(0.0, (float) $balance->allocated_days + (float) $balance->carry_forward_days - (float) $balance->used_days - $newPending);
        $balance->update([
            'pending_days' => $newPending,
            'remaining_days' => $newRem,
        ]);
    }
}
