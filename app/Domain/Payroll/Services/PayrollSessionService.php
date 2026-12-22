<?php

namespace App\Domain\Payroll\Services;

use App\Models\{EmployeeLoan, EmployeeLoanRepayment, HrPayrollAdjustment, HrSalaryRevision, PayrollRun, PayrollSession};
use App\Tenancy\FinancialYearContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollSessionService
{
    /**
     * Return the single active working payroll session for the current company.
     * - If the company has 0 sessions (brand-new company), auto-creates and activates the current month.
     * - If all existing sessions were intentionally closed ("Close Only"), returns null cleanly
     *   so HR can open the next custom session without hitting a duplicate-month error.
     */
    public function ensureActive(?int $userId = null): ?PayrollSession
    {
        $active = PayrollSession::where('is_active', true)->first();
        if ($active) {
            return $active;
        }

        $open = PayrollSession::where('status', 'OPEN')
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->first();

        if ($open) {
            $open->update(['is_active' => true]);

            return $open->fresh();
        }

        if (PayrollSession::exists()) {
            return null;
        }

        $now = now();

        return $this->create([
            'period_year' => (int) $now->year,
            'period_month' => (int) $now->month,
            'activate' => true,
        ], $userId);
    }

    /**
     * Suggest the next unused (year, month) period for opening a new payroll session.
     *
     * @return array{period_year:int, period_month:int}
     */
    public function suggestedNextPeriod(): array
    {
        $latest = PayrollSession::query()
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->first();

        if (! $latest) {
            $now = now();

            return ['period_year' => (int) $now->year, 'period_month' => (int) $now->month];
        }

        $next = Carbon::create($latest->period_year, $latest->period_month, 1)->addMonth();

        return ['period_year' => (int) $next->year, 'period_month' => (int) $next->month];
    }

    /**
     * Resolve the target session for a payroll operation.
     * - If an explicit session ID is supplied, return that exact session (caller validates assertWritable).
     * - Otherwise always bind to the single active working session (creating one for (year, month) only if none exists yet).
     */
    public function resolve(?int $sessionId, int $year, int $month, ?int $userId = null): PayrollSession
    {
        if ($sessionId) {
            return PayrollSession::findOrFail($sessionId);
        }

        $active = PayrollSession::where('is_active', true)->first();
        if ($active) {
            return $active;
        }

        $existingOpen = PayrollSession::where('period_year', $year)
            ->where('period_month', $month)
            ->where('status', 'OPEN')
            ->first();

        if ($existingOpen) {
            $existingOpen->update(['is_active' => true]);

            return $existingOpen->fresh();
        }

        if (PayrollSession::where('period_year', $year)->where('period_month', $month)->exists()) {
            throw ValidationException::withMessages([
                'payroll_session_id' => sprintf('No active payroll session is open (session %04d-%02d is already closed). Open a new payroll session first.', $year, $month),
            ]);
        }

        return $this->create([
            'period_year' => $year,
            'period_month' => $month,
            'activate' => true,
        ], $userId);
    }

    /**
     * Resolve an explicit session ID, or fall back to the company's single active session.
     */
    public function resolveOrActive(?int $sessionId = null, ?int $userId = null): ?PayrollSession
    {
        if ($sessionId) {
            return PayrollSession::findOrFail($sessionId);
        }

        return $this->ensureActive($userId);
    }

    /**
     * Open a new payroll session.
     * STRICT RULE: Only ONE active (non-closed) payroll session can exist at a time per company.
     */
    public function create(array $data, ?int $userId = null): PayrollSession
    {
        return DB::transaction(function () use ($data, $userId): PayrollSession {
            $existingActive = PayrollSession::query()
                ->where(function ($q) {
                    $q->where('is_active', true)
                        ->orWhereIn('status', ['OPEN', 'LOCKED']);
                })
                ->lockForUpdate()
                ->first();

            if ($existingActive) {
                throw ValidationException::withMessages([
                    'payroll_session_id' => "Only one payroll session can be active at a time. Close {$existingActive->name} ({$existingActive->code}) before opening a new session.",
                ]);
            }

            $year = (int) $data['period_year'];
            $month = (int) $data['period_month'];

            if (PayrollSession::where('period_year', $year)->where('period_month', $month)->exists()) {
                throw ValidationException::withMessages([
                    'period_month' => sprintf('Payroll session for %04d-%02d already exists.', $year, $month),
                ]);
            }

            $monthStart = Carbon::create($year, $month, 1);
            $startDate = ! empty($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : $monthStart->copy()->startOfMonth()->toDateString();
            $endDate = ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->toDateString() : $monthStart->copy()->endOfMonth()->toDateString();

            if ($endDate < $startDate) {
                throw ValidationException::withMessages(['end_date' => 'Session end date must be on or after start date.']);
            }

            $code = ! empty($data['code']) ? strtoupper(trim((string) $data['code'])) : sprintf('PS-%04d-%02d', $year, $month);
            $name = ! empty($data['name']) ? trim((string) $data['name']) : $monthStart->format('M Y');
            $fyId = app(FinancialYearContext::class)->id();

            return PayrollSession::create([
                'financial_year_id' => $fyId,
                'code' => $code,
                'name' => $name,
                'period_year' => $year,
                'period_month' => $month,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'status' => 'OPEN',
                'is_active' => true,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);
        });
    }

    /**
     * Activate a session only if no other session is currently active (enforces one active session at a time).
     */
    public function setActive(PayrollSession $session): PayrollSession
    {
        return DB::transaction(function () use ($session): PayrollSession {
            /** @var PayrollSession $locked */
            $locked = PayrollSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status === 'CLOSED') {
                throw ValidationException::withMessages([
                    'status' => "Cannot activate closed session {$locked->name}.",
                ]);
            }

            $otherActive = PayrollSession::where('is_active', true)
                ->where('id', '!=', $locked->id)
                ->first();

            if ($otherActive) {
                throw ValidationException::withMessages([
                    'status' => "Only one payroll session can be active at a time. Close {$otherActive->name} before activating {$locked->name}.",
                ]);
            }

            $locked->update(['is_active' => true]);

            return $locked->fresh();
        });
    }

    public function lock(PayrollSession $session): PayrollSession
    {
        if ($session->status === 'CLOSED') {
            throw ValidationException::withMessages(['status' => 'Closed sessions are already permanently locked.']);
        }
        $session->update(['status' => 'LOCKED']);

        return $session->fresh();
    }

    public function unlock(PayrollSession $session): PayrollSession
    {
        if ($session->status !== 'LOCKED') {
            throw ValidationException::withMessages(['status' => 'Only LOCKED sessions can be unlocked.']);
        }
        $session->update(['status' => 'OPEN']);

        return $session->fresh();
    }

    public const DEDUCTION_METHODS = ['ALL', 'NO', 'ONLY', 'EXCEPT'];

    /**
     * Permanently close the active payroll session (or close attendance & launch Stage 1 payroll)
     * with the selected Attendance Deduction Method (NO, ONLY, EXCEPT, ALL).
     */
    public function close(
        PayrollSession $session,
        ?int $userId = null,
        bool $openNext = true,
        string $deductionMethod = 'ALL',
        array $deductionEmployeeIds = [],
        bool $generatePayroll = false,
        ?string $postingDate = null,
    ): array {
        $deductionMethod = strtoupper(trim($deductionMethod ?: 'ALL'));
        if (! in_array($deductionMethod, self::DEDUCTION_METHODS, true)) {
            throw ValidationException::withMessages([
                'deduction_method' => 'Invalid deduction method. Choose NO, ONLY, EXCEPT, or ALL.',
            ]);
        }

        $empIds = array_values(array_unique(array_map('intval', $deductionEmployeeIds)));
        if (in_array($deductionMethod, ['ONLY', 'EXCEPT'], true) && empty($empIds)) {
            $label = $deductionMethod === 'ONLY' ? 'deduct' : 'exempt';
            throw ValidationException::withMessages([
                'deduction_employee_ids' => "Please select at least one employee to {$label} when using {$deductionMethod} deduction mode.",
            ]);
        }
        if (in_array($deductionMethod, ['NO', 'ALL'], true)) {
            $empIds = [];
        }

        return DB::transaction(function () use ($session, $userId, $openNext, $deductionMethod, $empIds, $generatePayroll, $postingDate): array {
            /** @var PayrollSession $locked */
            $locked = PayrollSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status === 'CLOSED') {
                throw ValidationException::withMessages(['status' => "Session {$locked->name} is already closed."]);
            }

            // Record the chosen Attendance Deduction Method on the session
            $locked->update([
                'deduction_method' => $deductionMethod,
                'deduction_employee_ids' => $empIds ?: null,
                'attendance_closed_at' => $locked->attendance_closed_at ?? now(),
            ]);

            // Optional SAG-ERP flow: "Close attendance & move employees' attendance to Payroll (Stage 1)"
            $generatedRun = null;
            if ($generatePayroll) {
                $existingRun = PayrollRun::where('payroll_session_id', $locked->id)
                    ->where('status', '!=', 'REVERSED')
                    ->exists();

                if (! $existingRun) {
                    $runDate = $postingDate ?: ($locked->end_date?->toDateString() ?? now()->toDateString());
                    $generatedRun = app(PayrollService::class)->generateMonthlyRun([
                        'payroll_session_id' => $locked->id,
                        'period_year' => $locked->period_year,
                        'period_month' => $locked->period_month,
                        'posting_date' => $runDate,
                        'deduction_method' => $deductionMethod,
                        'deduction_employee_ids' => $empIds,
                        'notes' => "Auto-generated on attendance close ({$deductionMethod} deduction)",
                    ], (int) ($userId ?? 0));

                    // Lock session so no further attendance/component edits occur while HR & Finance approve
                    $locked->update(['status' => 'LOCKED']);

                    return [
                        'closed_session' => $locked->fresh(),
                        'generated_run' => $generatedRun,
                        'next_session' => null,
                    ];
                }
            }

            $pendingDrafts = PayrollRun::where('payroll_session_id', $locked->id)
                ->whereIn('stage', ['GENERATED', 'HR_PENDING', 'HR_APPROVED'])
                ->where('status', '!=', 'REVERSED')
                ->count();

            if ($pendingDrafts > 0) {
                throw ValidationException::withMessages([
                    'status' => "Cannot close {$locked->name}: {$pendingDrafts} draft/unapproved payroll run(s) still require Finance approval or deletion.",
                ]);
            }

            $locked->update([
                'status' => 'CLOSED',
                'is_active' => false,
                'closed_by' => $userId,
                'closed_at' => now(),
            ]);

            $nextSession = null;
            if ($openNext) {
                $nextMonth = Carbon::create($locked->period_year, $locked->period_month, 1)->addMonth();
                if (! PayrollSession::where('period_year', $nextMonth->year)->where('period_month', $nextMonth->month)->exists()) {
                    $nextSession = $this->create([
                        'period_year' => (int) $nextMonth->year,
                        'period_month' => (int) $nextMonth->month,
                        'activate' => true,
                    ], $userId);
                }
            }

            return [
                'closed_session' => $locked->fresh(),
                'generated_run' => $generatedRun,
                'next_session' => $nextSession,
            ];
        });
    }

    /**
     * Strictly require that writes target the single ACTIVE and OPEN working session.
     */
    public function assertWritable(PayrollSession $session, string $action = 'modify payroll records'): void
    {
        if (! $session->is_active || $session->status !== 'OPEN') {
            $active = PayrollSession::where('is_active', true)->first();
            $hint = $active ? " Switch to active session {$active->name} to {$action}." : '';

            throw ValidationException::withMessages([
                'payroll_session_id' => "Payroll session {$session->name} is {$session->status}".(! $session->is_active ? ' (inactive)' : '').". Cannot {$action}.{$hint}",
            ]);
        }
    }

    /**
     * Consolidate all unlinked payroll records into the single active session and archive any extra non-active open sessions.
     */
    public function consolidateToSingleActive(?int $userId = null): array
    {
        $active = $this->ensureActive($userId);
        if (! $active) {
            return ['archived_extra_sessions' => 0, 'runs' => 0, 'adjustments' => 0, 'loans' => 0, 'repayments' => 0, 'revisions' => 0];
        }

        // Close any other non-active OPEN/LOCKED sessions so strictly one active session remains
        $archived = PayrollSession::where('id', '!=', $active->id)
            ->whereIn('status', ['OPEN', 'LOCKED'])
            ->update([
                'status' => 'CLOSED',
                'is_active' => false,
                'closed_by' => $userId,
                'closed_at' => now(),
            ]);

        $counts = [
            'archived_extra_sessions' => $archived,
            'runs' => PayrollRun::whereNull('payroll_session_id')->update(['payroll_session_id' => $active->id]),
            'adjustments' => HrPayrollAdjustment::whereNull('payroll_session_id')->update(['payroll_session_id' => $active->id]),
            'loans' => EmployeeLoan::whereNull('payroll_session_id')->update(['payroll_session_id' => $active->id]),
            'repayments' => EmployeeLoanRepayment::whereNull('payroll_session_id')->update(['payroll_session_id' => $active->id]),
            'revisions' => HrSalaryRevision::whereNull('payroll_session_id')->update(['payroll_session_id' => $active->id]),
        ];

        return $counts;
    }
}
