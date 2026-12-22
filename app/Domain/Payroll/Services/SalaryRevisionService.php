<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, HrSalaryRevision, User};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SalaryRevisionService
{
    public const REVISION_TYPES = [
        'INITIAL',
        'ANNUAL_INCREMENT',
        'PROMOTION',
        'MERIT',
        'MARKET_ADJUSTMENT',
        'CONFIRMATION',
        'STIPEND_CHANGE',
        'ADJUSTMENT',
        'DEMOTION',
    ];

    public const CHANGE_MODES = ['NEW_SALARY', 'FIXED_AMOUNT', 'PERCENTAGE'];

    /**
     * Compute derived daily (30-day basis) and hourly (8-hr shift) rates in minor units.
     *
     * @return array{per_day_minor:int, per_hour_minor:int}
     */
    public function computeRates(int $baseMinor): array
    {
        $perDay = $baseMinor > 0 ? (int) round($baseMinor / 30) : 0;
        $perHour = $baseMinor > 0 ? (int) round($baseMinor / 240) : 0;

        return [
            'per_day_minor' => $perDay,
            'per_hour_minor' => $perHour,
        ];
    }

    /**
     * Calculate new salary figures from previous salary and input mode.
     *
     * @return array{previous_base_minor:int, new_base_minor:int, increment_minor:int, increment_percent:float, per_day_minor:int, per_hour_minor:int}
     */
    public function calculate(int $previousBaseMinor, string $mode, float $value): array
    {
        $mode = strtoupper($mode);
        if (! in_array($mode, self::CHANGE_MODES, true)) {
            throw new InvalidArgumentException("Unsupported change mode: {$mode}");
        }

        if ($mode === 'NEW_SALARY') {
            $newBaseMinor = Money::fromDecimal($value)->minor;
            if ($newBaseMinor < 0) {
                throw new InvalidArgumentException('New salary cannot be negative.');
            }
            $incrementMinor = $newBaseMinor - $previousBaseMinor;
        } elseif ($mode === 'FIXED_AMOUNT') {
            $sign = $value < 0 ? -1 : 1;
            $incrementMinor = $sign * Money::fromDecimal(abs($value))->minor;
            $newBaseMinor = $previousBaseMinor + $incrementMinor;
            if ($newBaseMinor < 0) {
                throw new InvalidArgumentException('Resulting salary cannot be negative.');
            }
        } else {
            // PERCENTAGE
            $incrementMinor = (int) round($previousBaseMinor * ($value / 100));
            $newBaseMinor = $previousBaseMinor + $incrementMinor;
            if ($newBaseMinor < 0) {
                throw new InvalidArgumentException('Resulting salary cannot be negative.');
            }
        }

        $incrementPercent = $previousBaseMinor > 0
            ? round(($incrementMinor / $previousBaseMinor) * 100, 2)
            : ($newBaseMinor > 0 ? 100.00 : 0.00);

        $rates = $this->computeRates($newBaseMinor);

        return [
            'previous_base_minor' => $previousBaseMinor,
            'new_base_minor' => $newBaseMinor,
            'increment_minor' => $incrementMinor,
            'increment_percent' => $incrementPercent,
            'per_day_minor' => $rates['per_day_minor'],
            'per_hour_minor' => $rates['per_hour_minor'],
        ];
    }

    /**
     * Create (and optionally apply immediately) a salary revision / increment for one employee.
     */
    public function reviseEmployeeSalary(Employee $employee, array $payload, ?User $actor = null): HrSalaryRevision
    {
        return DB::transaction(function () use ($employee, $payload, $actor): HrSalaryRevision {
            /** @var Employee $emp */
            $emp = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $mode = strtoupper((string) ($payload['change_mode'] ?? 'NEW_SALARY'));
            $value = (float) ($payload['value'] ?? 0);
            $calc = $this->calculate($emp->base_salary_minor, $mode, $value);

            $prevStipend = (int) $emp->stipend_minor;
            $newStipend = array_key_exists('new_stipend', $payload) && $payload['new_stipend'] !== null && $payload['new_stipend'] !== ''
                ? Money::fromDecimal($payload['new_stipend'])->minor
                : $prevStipend;

            $effectiveDate = Carbon::parse($payload['effective_date'] ?? now()->toDateString())->toDateString();
            $effCarbon = Carbon::parse($effectiveDate);
            $session = app(PayrollSessionService::class)->resolve(
                ! empty($payload['payroll_session_id']) ? (int) $payload['payroll_session_id'] : null,
                (int) $effCarbon->year,
                (int) $effCarbon->month,
                $actor?->id,
            );
            $revisionType = strtoupper((string) ($payload['revision_type'] ?? 'ANNUAL_INCREMENT'));
            if (! in_array($revisionType, self::REVISION_TYPES, true)) {
                $revisionType = 'ANNUAL_INCREMENT';
            }

            $applyNow = (bool) ($payload['apply_immediately'] ?? true);
            $now = now();

            $revision = HrSalaryRevision::create([
                'company_id' => $emp->company_id,
                'payroll_session_id' => $session->id,
                'employee_id' => $emp->id,
                'revision_number' => $this->nextRevisionNumber($emp->company_id, (int) substr($effectiveDate, 0, 4)),
                'revision_type' => $revisionType,
                'change_mode' => $mode,
                'previous_base_minor' => $calc['previous_base_minor'],
                'new_base_minor' => $calc['new_base_minor'],
                'increment_minor' => $calc['increment_minor'],
                'increment_percent' => $calc['increment_percent'],
                'previous_stipend_minor' => $prevStipend,
                'new_stipend_minor' => $newStipend,
                'per_day_minor' => $calc['per_day_minor'],
                'per_hour_minor' => $calc['per_hour_minor'],
                'effective_date' => $effectiveDate,
                'status' => $applyNow ? 'APPLIED' : 'PENDING',
                'is_bulk_batch' => (bool) ($payload['is_bulk_batch'] ?? false),
                'batch_code' => $payload['batch_code'] ?? null,
                'remarks' => $payload['remarks'] ?? null,
                'created_by' => $actor?->id,
                'approved_by' => $applyNow ? $actor?->id : null,
                'approved_at' => $applyNow ? $now : null,
                'applied_at' => $applyNow ? $now : null,
            ]);

            if ($applyNow) {
                $updates = [
                    'base_salary_minor' => $calc['new_base_minor'],
                    'stipend_minor' => $newStipend,
                    'last_salary_revised_at' => $effectiveDate,
                    'last_increment_minor' => $calc['increment_minor'],
                ];

                // Optional compensation & payout metadata updates
                foreach (['payment_mode', 'bank_name', 'bank_account_title', 'bank_account_number', 'iban'] as $field) {
                    if (array_key_exists($field, $payload) && $payload[$field] !== null) {
                        $updates[$field] = $payload[$field];
                    }
                }
                foreach (['tax_exempt', 'eobi_enabled', 'pf_enabled'] as $boolField) {
                    if (array_key_exists($boolField, $payload) && $payload[$boolField] !== null) {
                        $updates[$boolField] = (bool) $payload[$boolField];
                    }
                }
                foreach (['pf_employee_percent', 'pf_employer_percent'] as $pctField) {
                    if (array_key_exists($pctField, $payload) && $payload[$pctField] !== null && $payload[$pctField] !== '') {
                        $updates[$pctField] = (float) $payload[$pctField];
                    }
                }

                $emp->update($updates);
            }

            return $revision->fresh(['employee.department', 'employee.designationRef', 'employee.location', 'creator', 'approver']);
        });
    }

    /**
     * Approve and apply a pending salary revision.
     */
    public function approveRevision(HrSalaryRevision $revision, ?User $actor = null): HrSalaryRevision
    {
        return DB::transaction(function () use ($revision, $actor): HrSalaryRevision {
            /** @var HrSalaryRevision $rev */
            $rev = HrSalaryRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();

            if ($rev->status !== 'PENDING') {
                throw new InvalidArgumentException("Only PENDING salary revisions can be approved (current: {$rev->status}).");
            }

            /** @var Employee $emp */
            $emp = Employee::whereKey($rev->employee_id)->lockForUpdate()->firstOrFail();

            $emp->update([
                'base_salary_minor' => $rev->new_base_minor,
                'stipend_minor' => $rev->new_stipend_minor,
                'last_salary_revised_at' => $rev->effective_date?->toDateString() ?? now()->toDateString(),
                'last_increment_minor' => $rev->increment_minor,
            ]);

            $now = now();
            $rev->update([
                'status' => 'APPLIED',
                'approved_by' => $actor?->id,
                'approved_at' => $now,
                'applied_at' => $now,
            ]);

            return $rev->fresh(['employee.department', 'employee.designationRef', 'creator', 'approver']);
        });
    }

    /**
     * Reject a pending salary revision without altering employee salary.
     */
    public function rejectRevision(HrSalaryRevision $revision, ?string $reason, ?User $actor = null): HrSalaryRevision
    {
        if ($revision->status !== 'PENDING') {
            throw new InvalidArgumentException("Only PENDING salary revisions can be rejected (current: {$revision->status}).");
        }

        $remarks = trim((string) $revision->remarks);
        if ($reason) {
            $remarks = $remarks ? "{$remarks} | Rejected: {$reason}" : "Rejected: {$reason}";
        }

        $revision->update([
            'status' => 'REJECTED',
            'approved_by' => $actor?->id,
            'approved_at' => now(),
            'remarks' => $remarks ?: null,
        ]);

        return $revision->fresh(['employee.department', 'employee.designationRef', 'creator', 'approver']);
    }

    /**
     * Preview or apply a bulk salary increment across filtered employees.
     *
     * @return array{dry_run:bool, batch_code:?string, affected_count:int, current_monthly_minor:int, new_monthly_minor:int, monthly_delta_minor:int, annual_delta_minor:int, rows:array}
     */
    public function bulkIncrement(array $payload, ?User $actor = null): array
    {
        $mode = strtoupper((string) ($payload['change_mode'] ?? 'PERCENTAGE'));
        if (! in_array($mode, ['PERCENTAGE', 'FIXED_AMOUNT'], true)) {
            throw new InvalidArgumentException('Bulk increment supports PERCENTAGE or FIXED_AMOUNT mode.');
        }

        $value = (float) ($payload['value'] ?? 0);
        if ($value == 0.0) {
            throw new InvalidArgumentException('Increment value must be non-zero.');
        }

        $dryRun = (bool) ($payload['dry_run'] ?? false);
        $effectiveDate = Carbon::parse($payload['effective_date'] ?? now()->toDateString())->toDateString();
        $revisionType = strtoupper((string) ($payload['revision_type'] ?? 'ANNUAL_INCREMENT'));
        $applyImmediately = (bool) ($payload['apply_immediately'] ?? true);

        $query = Employee::with(['department:id,code,name', 'designationRef:id,title', 'location:id,name'])
            ->whereIn('status', ['ACTIVE', 'PROBATION'])
            ->where('is_active', true)
            ->orderBy('name');

        if (! empty($payload['department_id'])) {
            $query->where('department_id', (int) $payload['department_id']);
        }
        if (! empty($payload['designation_id'])) {
            $query->where('designation_id', (int) $payload['designation_id']);
        }
        if (! empty($payload['location_id'])) {
            $query->where('location_id', (int) $payload['location_id']);
        }
        if (! empty($payload['employment_type'])) {
            $query->where('employment_type', $payload['employment_type']);
        }
        if (! empty($payload['employee_ids']) && is_array($payload['employee_ids'])) {
            $query->whereIn('id', array_map('intval', $payload['employee_ids']));
        }

        $employees = $query->get();
        if ($employees->isEmpty()) {
            throw new InvalidArgumentException('No active employees match the selected filters.');
        }

        $previewRows = [];
        $currentTotal = 0;
        $newTotal = 0;

        foreach ($employees as $emp) {
            $calc = $this->calculate($emp->base_salary_minor, $mode, $value);
            $currentTotal += $calc['previous_base_minor'];
            $newTotal += $calc['new_base_minor'];
            $previewRows[] = [
                'employee_id' => $emp->id,
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'department' => $emp->department?->name,
                'designation' => $emp->designationRef?->title ?? $emp->designation,
                'previous_base_minor' => $calc['previous_base_minor'],
                'increment_minor' => $calc['increment_minor'],
                'increment_percent' => $calc['increment_percent'],
                'new_base_minor' => $calc['new_base_minor'],
                'per_day_minor' => $calc['per_day_minor'],
                'per_hour_minor' => $calc['per_hour_minor'],
            ];
        }

        $monthlyDelta = $newTotal - $currentTotal;

        if ($dryRun) {
            return [
                'dry_run' => true,
                'batch_code' => null,
                'affected_count' => $employees->count(),
                'current_monthly_minor' => $currentTotal,
                'new_monthly_minor' => $newTotal,
                'monthly_delta_minor' => $monthlyDelta,
                'annual_delta_minor' => $monthlyDelta * 12,
                'rows' => $previewRows,
            ];
        }

        $companyId = (int) $employees->first()->company_id;
        $year = (int) substr($effectiveDate, 0, 4);
        $batchCode = $this->nextBatchCode($companyId, $year);

        DB::transaction(function () use ($employees, $mode, $value, $effectiveDate, $revisionType, $applyImmediately, $batchCode, $payload, $actor): void {
            foreach ($employees as $emp) {
                $this->reviseEmployeeSalary($emp, [
                    'change_mode' => $mode,
                    'value' => $value,
                    'effective_date' => $effectiveDate,
                    'revision_type' => $revisionType,
                    'apply_immediately' => $applyImmediately,
                    'is_bulk_batch' => true,
                    'batch_code' => $batchCode,
                    'remarks' => $payload['remarks'] ?? "Bulk increment batch {$batchCode}",
                ], $actor);
            }
        });

        return [
            'dry_run' => false,
            'batch_code' => $batchCode,
            'affected_count' => $employees->count(),
            'current_monthly_minor' => $currentTotal,
            'new_monthly_minor' => $newTotal,
            'monthly_delta_minor' => $monthlyDelta,
            'annual_delta_minor' => $monthlyDelta * 12,
            'rows' => $previewRows,
        ];
    }

    protected function nextRevisionNumber(int $companyId, int $year): string
    {
        $prefix = "INC-{$year}-";
        $latest = HrSalaryRevision::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('revision_number', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('revision_number');
        $existingMax = ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) ? (int) $m[1] : 0;

        return \App\Support\Numbers::nextSequential('INC', (string) $year, $prefix, 4, $existingMax, $companyId);
    }

    protected function nextBatchCode(int $companyId, int $year): string
    {
        $prefix = "BULK-{$year}-";
        $latest = HrSalaryRevision::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('batch_code', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('batch_code');
        $existingMax = ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) ? (int) $m[1] : 0;

        return \App\Support\Numbers::nextSequential('BULK', (string) $year, $prefix, 3, $existingMax, $companyId);
    }
}
