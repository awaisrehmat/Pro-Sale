<?php

namespace App\Domain\Hr\Services;

use App\Models\{
    Employee,
    HrAttendancePunch,
    HrAttendanceRecord,
    HrBiometricDevice,
    HrGracePeriod,
    HrHoliday,
    HrRosterEnrollment,
    HrTimeAdjustment
};
use Carbon\Carbon;
use Illuminate\Support\Facades\{Crypt, DB, Http};
use Illuminate\Validation\ValidationException;

class AttendanceEngineService
{
    public const DAY_KEYS = [
        0 => 'sun',
        1 => 'mon',
        2 => 'tue',
        3 => 'wed',
        4 => 'thu',
        5 => 'fri',
        6 => 'sat',
    ];

    /**
     * Resolve effective shift/roster schedule for an employee on a specific date.
     */
    public function resolveSchedule(Employee $employee, Carbon $date): array
    {
        $holiday = HrHoliday::whereDate('holiday_date', $date->toDateString())->first();
        $dayKey = self::DAY_KEYS[$date->dayOfWeek];

        $enrollment = HrRosterEnrollment::with('roster.defaultShift')
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()))
            ->latest('effective_from')
            ->first();

        if ($enrollment && $enrollment->roster) {
            $roster = $enrollment->roster;
            $slot = $roster->weekly_schedule[$dayKey] ?? ['off' => false, 'start' => '09:00', 'end' => '18:00'];
            $isOff = (bool) ($slot['off'] ?? false);

            return [
                'is_holiday' => (bool) $holiday,
                'holiday_name' => $holiday?->name,
                'is_weekly_off' => $isOff,
                'roster_id' => $roster->id,
                'shift_id' => $roster->default_shift_id ?? $employee->shift_id,
                'scheduled_in' => $isOff ? null : ($slot['start'] ?? '09:00'),
                'scheduled_out' => $isOff ? null : ($slot['end'] ?? '18:00'),
                'grace_in_minutes' => (int) $roster->grace_in_minutes,
                'grace_out_minutes' => (int) $roster->grace_out_minutes,
            ];
        }

        $shift = $employee->shift;
        $weeklyOffs = is_array($shift?->weekly_off_days) ? $shift->weekly_off_days : [0];
        $isOff = in_array($date->dayOfWeek, array_map('intval', $weeklyOffs), true);

        return [
            'is_holiday' => (bool) $holiday,
            'holiday_name' => $holiday?->name,
            'is_weekly_off' => $isOff,
            'roster_id' => null,
            'shift_id' => $shift?->id,
            'scheduled_in' => $isOff ? null : ($shift?->start_time ?? '09:00'),
            'scheduled_out' => $isOff ? null : ($shift?->end_time ?? '18:00'),
            'grace_in_minutes' => (int) ($shift?->grace_in_minutes ?? 15),
            'grace_out_minutes' => (int) ($shift?->grace_out_minutes ?? 10),
        ];
    }

    /**
     * Record or recalculate an employee's attendance for a date with Grace Bank & Leave Guards.
     */
    public function recordAttendance(
        Employee $employee,
        Carbon $date,
        ?Carbon $checkIn = null,
        ?Carbon $checkOut = null,
        string $source = 'MANUAL',
        ?string $forcedStatus = null,
        ?string $remarks = null,
        ?int $actorId = null,
        bool $forceOverwriteLeave = false
    ): HrAttendanceRecord {
        return DB::transaction(function () use ($employee, $date, $checkIn, $checkOut, $source, $forcedStatus, $remarks, $actorId, $forceOverwriteLeave) {
            $dateStr = $date->toDateString();
            $existing = HrAttendanceRecord::where('employee_id', $employee->id)
                ->whereDate('attendance_date', $dateStr)
                ->lockForUpdate()
                ->first();

            // Approved-Leave Protection (matching sag-erp rule)
            if ($existing && $existing->status === 'LE' && ! $forceOverwriteLeave && $forcedStatus !== 'LE') {
                return $existing;
            }

            $schedule = $this->resolveSchedule($employee, $date);
            $prevGraceUsed = (int) ($existing?->grace_used_minutes ?? 0);

            $scheduledInDt = $schedule['scheduled_in'] ? Carbon::parse($dateStr.' '.$schedule['scheduled_in']) : null;
            $scheduledOutDt = $schedule['scheduled_out'] ? Carbon::parse($dateStr.' '.$schedule['scheduled_out']) : null;
            if ($scheduledInDt && $scheduledOutDt && $scheduledOutDt->lte($scheduledInDt)) {
                $scheduledOutDt->addDay(); // Night shift crossing midnight
            }
            $scheduledMinutes = ($scheduledInDt && $scheduledOutDt) ? (int) $scheduledInDt->diffInMinutes($scheduledOutDt) : 540;

            $rawLateMinutes = 0;
            $earlyOutMinutes = 0;
            $workedMinutes = 0;
            $overtimeMinutes = 0;
            $graceUsedMinutes = 0;

            if ($checkIn && $scheduledInDt && $checkIn->gt($scheduledInDt)) {
                $rawLateMinutes = (int) $scheduledInDt->diffInMinutes($checkIn);
            }

            if ($checkIn && $checkOut && $checkOut->gt($checkIn)) {
                $workedMinutes = (int) $checkIn->diffInMinutes($checkOut);
            }

            if ($checkOut && $scheduledOutDt) {
                if ($checkOut->lt($scheduledOutDt)) {
                    $earlyDiff = (int) $checkOut->diffInMinutes($scheduledOutDt);
                    if ($earlyDiff > $schedule['grace_out_minutes']) {
                        $earlyOutMinutes = $earlyDiff;
                    }
                } elseif ($checkOut->gt($scheduledOutDt)) {
                    $ot = (int) $scheduledOutDt->diffInMinutes($checkOut);
                    if ($ot >= 15) {
                        $overtimeMinutes = $ot;
                    }
                }
            } elseif (($schedule['is_holiday'] || $schedule['is_weekly_off']) && $workedMinutes >= 30) {
                // Worked on a weekly off or holiday -> full worked duration counts as overtime
                $overtimeMinutes = $workedMinutes;
            }

            // Apply per-shift grace buffer + monthly Grace Period bank
            $effectiveLateMinutes = 0;
            if ($rawLateMinutes > $schedule['grace_in_minutes']) {
                $graceBank = $this->ensureGracePeriod($employee, (int) $date->format('Y'), (int) $date->format('n'));
                // Restore previously consumed grace for this date before re-evaluating
                $available = $graceBank->remaining_minutes + $prevGraceUsed;

                if ($available >= $rawLateMinutes) {
                    $graceUsedMinutes = $rawLateMinutes;
                    $effectiveLateMinutes = 0;
                } else {
                    $graceUsedMinutes = 0;
                    $effectiveLateMinutes = $rawLateMinutes;
                }

                $newUsed = max(0, $graceBank->used_minutes - $prevGraceUsed + $graceUsedMinutes);
                $graceBank->update([
                    'used_minutes' => $newUsed,
                    'remaining_minutes' => max(0, $graceBank->total_minutes - $newUsed),
                ]);
            } elseif ($prevGraceUsed > 0) {
                $graceBank = $this->ensureGracePeriod($employee, (int) $date->format('Y'), (int) $date->format('n'));
                $newUsed = max(0, $graceBank->used_minutes - $prevGraceUsed);
                $graceBank->update([
                    'used_minutes' => $newUsed,
                    'remaining_minutes' => max(0, $graceBank->total_minutes - $newUsed),
                ]);
            }

            // Determine final status code
            if ($forcedStatus) {
                $status = $forcedStatus;
            } elseif ($checkIn) {
                if ($checkOut && $workedMinutes > 0 && $workedMinutes < (int) round($scheduledMinutes * 0.5)) {
                    $status = 'HD';
                } elseif ($effectiveLateMinutes > 0) {
                    $status = 'L';
                } else {
                    $status = 'P';
                }
            } elseif ($schedule['is_holiday']) {
                $status = 'H';
            } elseif ($schedule['is_weekly_off']) {
                $status = 'WO';
            } elseif ($employee->is_attendance_exempt) {
                $status = 'E';
            } else {
                $status = 'A';
            }

            $otStatus = $existing?->overtime_status ?? 'NONE';
            $otApproved = (int) ($existing?->overtime_approved_minutes ?? 0);
            if ($overtimeMinutes > 0 && $otStatus === 'NONE') {
                $otStatus = 'PENDING';
            } elseif ($overtimeMinutes === 0) {
                $otStatus = 'NONE';
                $otApproved = 0;
            }

            $attributes = [
                'roster_id' => $schedule['roster_id'],
                'shift_id' => $schedule['shift_id'],
                'scheduled_in' => $schedule['scheduled_in'],
                'scheduled_out' => $schedule['scheduled_out'],
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'check_in_source' => $checkIn ? $source : null,
                'check_out_source' => $checkOut ? $source : null,
                'status' => $status,
                'late_minutes' => $effectiveLateMinutes,
                'early_out_minutes' => $earlyOutMinutes,
                'worked_minutes' => $workedMinutes,
                'grace_used_minutes' => $graceUsedMinutes,
                'overtime_minutes' => $overtimeMinutes,
                'overtime_approved_minutes' => $otApproved,
                'overtime_status' => $otStatus,
                'remarks' => $remarks ?? $existing?->remarks ?? ($schedule['is_holiday'] ? $schedule['holiday_name'] : null),
                'marked_by' => $actorId ?? $existing?->marked_by,
            ];

            if ($existing) {
                $existing->update($attributes);

                return $existing->fresh();
            }

            return HrAttendanceRecord::create([
                'employee_id' => $employee->id,
                'attendance_date' => $dateStr,
                ...$attributes,
            ]);
        });
    }

    /**
     * Pre-generate daily attendance sheet for active employees without overwriting punched/leave rows.
     */
    public function generateDailySheet(Carbon $from, Carbon $to, ?int $departmentId = null, ?int $actorId = null): array
    {
        $employees = Employee::with('shift')
            ->whereIn('status', ['ACTIVE', 'PROBATION'])
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->get();

        $created = 0;
        $skipped = 0;

        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $dateStr = $cursor->toDateString();
            foreach ($employees as $emp) {
                if ($emp->joining_date && $emp->joining_date->gt($cursor)) {
                    continue;
                }
                $exists = HrAttendanceRecord::where('employee_id', $emp->id)
                    ->whereDate('attendance_date', $dateStr)
                    ->exists();
                if ($exists) {
                    $skipped++;
                    continue;
                }
                $this->recordAttendance($emp, $cursor->copy(), null, null, 'SYSTEM', null, null, $actorId);
                $created++;
            }
            $cursor->addDay();
        }

        return ['created' => $created, 'skipped_existing' => $skipped];
    }

    /**
     * Import attendance punches from CSV content (columns: code, punch_time [, direction]).
     */
    public function importCsvPunches(string $csvContent, ?int $actorId = null): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent));
        $employeesByBio = Employee::all()->filter(fn ($e) => ! empty($e->biometric_code))->keyBy('biometric_code');
        $employeesByCode = Employee::all()->keyBy(fn ($e) => strtoupper($e->employee_code));

        $inserted = 0;
        $duplicates = 0;
        $unmatched = [];
        $affectedPairs = [];

        foreach ($lines as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = str_getcsv($line);
            if ($idx === 0 && isset($cols[0]) && preg_match('/code|emp|bio/i', $cols[0]) && isset($cols[1]) && preg_match('/time|date|punch/i', $cols[1])) {
                continue; // Header row
            }
            $code = trim((string) ($cols[0] ?? ''));
            $timeRaw = trim((string) ($cols[1] ?? ''));
            $dir = strtoupper(trim((string) ($cols[2] ?? 'AUTO')));
            if (! in_array($dir, ['IN', 'OUT', 'AUTO'], true)) {
                $dir = 'AUTO';
            }
            if ($code === '' || $timeRaw === '') {
                continue;
            }

            try {
                $punchTime = Carbon::parse($timeRaw);
            } catch (\Throwable) {
                continue;
            }

            $emp = $employeesByBio->get($code) ?? $employeesByCode->get(strtoupper($code));
            if (! $emp) {
                $unmatched[$code] = true;
                continue;
            }

            $bioKey = $emp->biometric_code ?: $emp->employee_code;
            $exists = HrAttendancePunch::where('biometric_code', $bioKey)
                ->where('punch_time', $punchTime->format('Y-m-d H:i:s'))
                ->exists();
            if ($exists) {
                $duplicates++;
                continue;
            }

            HrAttendancePunch::create([
                'employee_id' => $emp->id,
                'biometric_code' => $bioKey,
                'punch_time' => $punchTime,
                'punch_direction' => $dir,
                'source' => 'CSV_IMPORT',
                'raw_payload' => ['row' => $cols],
            ]);
            $inserted++;
            $affectedPairs[$emp->id.'|'.$punchTime->toDateString()] = [$emp, $punchTime->toDateString()];
        }

        $recalculated = $this->recalculateFromPunches($affectedPairs, 'CSV', $actorId);

        return [
            'punches_imported' => $inserted,
            'duplicates_skipped' => $duplicates,
            'days_recalculated' => $recalculated,
            'unmatched_codes' => array_keys($unmatched),
        ];
    }

    /**
     * Sync attendance transactions from a ZKTeco BioTime HTTP API server (with JWT refresh).
     */
    public function syncBioTimeDevice(HrBiometricDevice $device, Carbon $from, Carbon $to, ?int $actorId = null): array
    {
        $baseUrl = rtrim($device->base_url, '/');
        $parsed = parse_url($baseUrl);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0', '169.254.169.254'], true)) {
            throw ValidationException::withMessages(['device_id' => 'Blocked unsafe biometric device host.']);
        }

        $unwrap = static function (?string $val): ?string {
            if ($val === null || $val === '') {
                return null;
            }
            try {
                // Backward compatibility for legacy double-encrypted rows
                return Crypt::decryptString($val);
            } catch (\Throwable) {
                return $val;
            }
        };

        $token = $unwrap($device->api_token_encrypted);

        $authenticate = function () use ($device, $baseUrl, $unwrap): string {
            $password = $unwrap($device->password_encrypted) ?? '';
            $authRes = Http::timeout(15)->post("{$baseUrl}/jwt-api-token-auth/", [
                'username' => $device->username,
                'password' => $password,
            ]);
            if (! $authRes->successful() || ! $authRes->json('token')) {
                throw ValidationException::withMessages([
                    'device_id' => 'BioTime authentication failed (HTTP '.$authRes->status().'). Verify device URL and credentials.',
                ]);
            }
            $newToken = (string) $authRes->json('token');
            $device->update(['api_token_encrypted' => $newToken]);

            return $newToken;
        };

        try {
            if (! $token) {
                $token = $authenticate();
            }

            $params = [
                'start_time' => $from->copy()->startOfDay()->format('Y-m-d H:i:s'),
                'end_time' => $to->copy()->endOfDay()->format('Y-m-d H:i:s'),
                'page_size' => 1000,
            ];

            $res = Http::timeout(20)->withHeaders(['Authorization' => "JWT {$token}"])->get("{$baseUrl}/iclock/api/transactions/", $params);
            if ($res->status() === 401) {
                $token = $authenticate();
                $res = Http::timeout(20)->withHeaders(['Authorization' => "JWT {$token}"])->get("{$baseUrl}/iclock/api/transactions/", $params);
            }

            if (! $res->successful()) {
                throw ValidationException::withMessages([
                    'device_id' => 'BioTime server returned HTTP '.$res->status().'.',
                ]);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('BioTime sync connection failed', ['device_id' => $device->id, 'error' => $e->getMessage()]);
            throw ValidationException::withMessages([
                'device_id' => 'Could not reach the configured biometric server. Check network connectivity and server status.',
            ]);
        }

        $rows = $res->json('data') ?? $res->json('results') ?? [];
        $employeesByBio = Employee::all()->filter(fn ($e) => ! empty($e->biometric_code))->keyBy('biometric_code');

        $inserted = 0;
        $duplicates = 0;
        $unmatched = [];
        $affectedPairs = [];

        foreach ($rows as $row) {
            $bioCode = trim((string) ($row['emp_code'] ?? $row['biometric_code'] ?? ''));
            $punchRaw = (string) ($row['punch_time'] ?? '');
            if ($bioCode === '' || $punchRaw === '') {
                continue;
            }
            $emp = $employeesByBio->get($bioCode);
            if (! $emp) {
                $unmatched[$bioCode] = true;
                continue;
            }
            $punchTime = Carbon::parse($punchRaw);
            $exists = HrAttendancePunch::where('biometric_code', $bioCode)
                ->where('punch_time', $punchTime->format('Y-m-d H:i:s'))
                ->exists();
            if ($exists) {
                $duplicates++;
                continue;
            }

            HrAttendancePunch::create([
                'employee_id' => $emp->id,
                'biometric_code' => $bioCode,
                'device_id' => $device->id,
                'punch_time' => $punchTime,
                'punch_direction' => 'AUTO',
                'source' => 'ZKTECO_BIOTIME',
                'raw_payload' => $row,
            ]);
            $inserted++;
            $affectedPairs[$emp->id.'|'.$punchTime->toDateString()] = [$emp, $punchTime->toDateString()];
        }

        $recalculated = $this->recalculateFromPunches($affectedPairs, 'BIOMETRIC', $actorId);
        $device->update(['last_synced_at' => now()]);

        return [
            'device' => $device->name,
            'punches_imported' => $inserted,
            'duplicates_skipped' => $duplicates,
            'days_recalculated' => $recalculated,
            'unmatched_codes' => array_keys($unmatched),
        ];
    }

    /**
     * Two-stage Time Adjustment approval (Manager -> HR) that recalculates attendance upon HR approval.
     */
    public function decideTimeAdjustment(HrTimeAdjustment $adjustment, string $stage, string $decision, ?string $remarks, int $actorId): HrTimeAdjustment
    {
        return DB::transaction(function () use ($adjustment, $stage, $decision, $remarks, $actorId) {
            $stage = strtoupper($stage);
            $decision = strtoupper($decision);

            if ($stage === 'MANAGER') {
                $adjustment->update([
                    'manager_status' => $decision,
                    'manager_by' => $actorId,
                    'manager_at' => now(),
                    'decision_remarks' => $remarks ?? $adjustment->decision_remarks,
                ]);

                if ($decision === 'REJECTED') {
                    $adjustment->update(['hr_status' => 'REJECTED']);
                }

                return $adjustment->fresh();
            }

            // HR Final Approval / Rejection
            if ($decision === 'APPROVED' && $adjustment->manager_status === 'REJECTED') {
                throw ValidationException::withMessages(['stage' => 'Cannot approve a time adjustment already rejected by the manager.']);
            }

            $adjustment->update([
                'manager_status' => $adjustment->manager_status === 'PENDING' ? $decision : $adjustment->manager_status,
                'manager_by' => $adjustment->manager_by ?? $actorId,
                'manager_at' => $adjustment->manager_at ?? now(),
                'hr_status' => $decision,
                'hr_by' => $actorId,
                'hr_at' => now(),
                'decision_remarks' => $remarks ?? $adjustment->decision_remarks,
            ]);

            if ($decision === 'APPROVED') {
                $emp = $adjustment->employee()->with('shift')->firstOrFail();
                $dateStr = $adjustment->attendance_date->toDateString();
                $existing = HrAttendanceRecord::where('employee_id', $emp->id)->whereDate('attendance_date', $dateStr)->first();

                $checkIn = $adjustment->requested_check_in
                    ? Carbon::parse($dateStr.' '.$adjustment->requested_check_in)
                    : $existing?->check_in;
                $checkOut = $adjustment->requested_check_out
                    ? Carbon::parse($dateStr.' '.$adjustment->requested_check_out)
                    : $existing?->check_out;

                if ($checkIn && $checkOut && $checkOut->lt($checkIn)) {
                    $checkOut->addDay();
                }

                $this->recordAttendance(
                    $emp,
                    Carbon::parse($dateStr),
                    $checkIn,
                    $checkOut,
                    'ADJUSTMENT',
                    null,
                    'Adjusted: '.$adjustment->reason,
                    $actorId,
                    true
                );
            }

            return $adjustment->fresh(['employee', 'manager:id,name', 'hrActor:id,name']);
        });
    }

    public function ensureGracePeriod(Employee $employee, int $year, int $month, int $defaultMinutes = 60): HrGracePeriod
    {
        return HrGracePeriod::firstOrCreate(
            ['employee_id' => $employee->id, 'year' => $year, 'month' => $month],
            ['total_minutes' => $defaultMinutes, 'used_minutes' => 0, 'remaining_minutes' => $defaultMinutes]
        );
    }

    private function recalculateFromPunches(array $affectedPairs, string $source, ?int $actorId): int
    {
        $count = 0;
        foreach ($affectedPairs as [$emp, $dateStr]) {
            $punches = HrAttendancePunch::where('employee_id', $emp->id)
                ->whereDate('punch_time', $dateStr)
                ->orderBy('punch_time')
                ->get();

            if ($punches->isEmpty()) {
                continue;
            }

            $checkIn = $punches->first()->punch_time;
            $checkOut = $punches->count() > 1 ? $punches->last()->punch_time : null;

            $this->recordAttendance($emp, Carbon::parse($dateStr), $checkIn, $checkOut, $source, null, null, $actorId);
            $count++;
        }

        return $count;
    }
}
