<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Events\{PayrollPaid, PayrollPosted};
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, EmployeeLoan, EmployeeLoanRepayment, HrAttendanceRecord, HrConfiguration, HrPayrollAdjustment, PayrollItem, PayrollRun};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Validation\ValidationException;

class PayrollService
{
    public const DEFAULT_EOBI_EMPLOYEE_MINOR = 370_00; // Standard employee EOBI contribution (PKR 370)

    public function __construct(
        private readonly AccountingPostingService $accounting,
        private readonly TaxCalculatorService $taxCalculator,
        private readonly PayrollSessionService $sessions,
    ) {}

    /**
     * STAGE 1 (GENERATED): Auto-generate monthly payroll from Employees, Attendance, Approved Overtime,
     * Allowances/Bonuses/Arrears/Fines, Progressive FBR Tax Slabs, EOBI, PF, and Active Employee Loans.
     * No GL posting occurs until Finance Approval (Stage 3).
     */
    public function generateMonthlyRun(array $data, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();

            $explicitSessionId = ! empty($data['payroll_session_id']) ? (int) $data['payroll_session_id'] : null;
            $session = $this->sessions->resolve($explicitSessionId, (int) $data['period_year'], (int) $data['period_month'], $userId);
            $this->sessions->assertWritable($session, 'generate payroll runs');

            $year = $explicitSessionId ? (int) $session->period_year : (int) $data['period_year'];
            $month = $explicitSessionId ? (int) $session->period_month : (int) $data['period_month'];
            $postingDate = (string) $data['posting_date'];
            $departmentId = ! empty($data['department_id']) ? (int) $data['department_id'] : null;

            $existingActive = PayrollRun::where('period_year', $year)
                ->where('period_month', $month)
                ->whereNotIn('status', ['REVERSED'])
                ->when(! $departmentId, fn ($q) => $q)
                ->exists();

            if ($existingActive && empty($data['allow_multiple'])) {
                throw ValidationException::withMessages([
                    'period_month' => "A payroll run already exists for {$year}-".str_pad((string) $month, 2, '0', STR_PAD_LEFT).'. Open it in the 5-stage pipeline or reverse/delete it first.',
                ]);
            }

            $employees = Employee::with(['department:id,code,name', 'designationRef:id,title', 'shift'])
                ->whereIn('status', ['ACTIVE', 'PROBATION'])
                ->where('is_active', true)
                ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
                ->orderBy('employee_code')
                ->get();

            if ($employees->isEmpty()) {
                throw ValidationException::withMessages(['department_id' => 'No active employees found to generate payroll for.']);
            }

            $fromDate = $session->start_date ? $session->start_date->copy() : Carbon::createFromDate($year, $month, 1)->startOfMonth();
            $toDate = $session->end_date ? $session->end_date->copy() : $fromDate->copy()->endOfMonth();
            $daysInMonth = max(28, (int) $fromDate->diffInDays($toDate) + 1);

            $empIds = $employees->pluck('id')->all();

            // Attendance records for the month
            $attendanceByEmp = HrAttendanceRecord::whereIn('employee_id', $empIds)
                ->whereDate('attendance_date', '>=', $fromDate->toDateString())
                ->whereDate('attendance_date', '<=', $toDate->toDateString())
                ->get()
                ->groupBy('employee_id');

            // Approved UNPAID leaves (LWP / is_paid=false) overlapping this payroll window
            $unpaidLeavesByEmp = \App\Models\HrLeaveRequest::with('leaveType:id,code,name,is_paid')
                ->whereIn('employee_id', $empIds)
                ->where('status', 'APPROVED')
                ->whereDate('from_date', '<=', $toDate->toDateString())
                ->whereDate('to_date', '>=', $fromDate->toDateString())
                ->whereHas('leaveType', fn ($q) => $q->where('is_paid', false)->orWhere('code', 'LWP'))
                ->get()
                ->groupBy('employee_id');

            // Approved pay components for this month (plus recurring components from earlier periods)
            $adjustmentsByEmp = HrPayrollAdjustment::whereIn('employee_id', $empIds)
                ->where('status', 'APPROVED')
                ->where(function ($q) use ($year, $month) {
                    $q->where(fn ($sub) => $sub->where('period_year', $year)->where('period_month', $month))
                        ->orWhere(fn ($sub) => $sub->where('is_recurring', true)
                            ->where(fn ($dt) => $dt->where('period_year', '<', $year)
                                ->orWhere(fn ($same) => $same->where('period_year', $year)->where('period_month', '<=', $month))));
                })
                ->get()
                ->groupBy('employee_id');

            // Active salary-deductible loans & due salary advances (MANUAL-only loans are excluded from payroll auto-deduction)
            $activeLoans = EmployeeLoan::query()
                ->whereIn('employee_id', $empIds)
                ->where('status', 'ACTIVE')
                ->where('remaining_minor', '>', 0)
                ->whereIn('repayment_mode', ['SALARY', 'BOTH'])
                ->where(function ($q) use ($year, $month) {
                    $q->whereNull('target_period_year')
                        ->orWhere('target_period_year', '<', $year)
                        ->orWhere(fn ($same) => $same->where('target_period_year', $year)->where('target_period_month', '<=', $month));
                })
                ->orderByRaw("CASE WHEN loan_type = 'SALARY_ADVANCE' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->get()
                ->groupBy('employee_id');

            $totals = [
                'gross' => 0,
                'allowances' => 0,
                'overtime' => 0,
                'bonuses_arrears' => 0,
                'attendance_ded' => 0,
                'loan_ded' => 0,
                'tax' => 0,
                'eobi' => 0,
                'pf_emp' => 0,
                'pf_er' => 0,
                'other_ded' => 0,
                'net' => 0,
            ];
            $hrConfig = HrConfiguration::forActiveCompany();
            $deductionMethod = strtoupper((string) ($data['deduction_method'] ?? $session->deduction_method ?? $hrConfig->default_deduction_method ?? 'ALL'));
            $deductionEmpIds = array_map('intval', (array) ($data['deduction_employee_ids'] ?? $session->deduction_employee_ids ?? []));

            $prepared = [];
            $appliedAdjustmentIds = [];

            foreach ($employees as $emp) {
                $baseMinor = (int) $emp->base_salary_minor;
                $stipendMinor = (int) $emp->stipend_minor;
                if ($baseMinor + $stipendMinor <= 0) {
                    continue;
                }

                $empAdjs = $adjustmentsByEmp->get($emp->id, collect());
                $allowancesMinor = 0;
                $fuelWelfareMinor = 0;
                $bonusArrearsMinor = 0;
                $otherDeductionsMinor = 0;
                $taxableAdditions = 0;
                $earningLines = [
                    ['label' => 'Basic Salary', 'amount_minor' => $baseMinor],
                ];
                if ($stipendMinor > 0) {
                    $earningLines[] = ['label' => 'Stipend', 'amount_minor' => $stipendMinor];
                }
                $deductionLines = [];

                foreach ($empAdjs as $adj) {
                    if ($adj->direction === 'EARNING') {
                        if (in_array($adj->category, ['FUEL', 'WELFARE'], true)) {
                            $fuelWelfareMinor += $adj->amount_minor;
                        } elseif (in_array($adj->category, ['BONUS', 'ARREARS'], true)) {
                            $bonusArrearsMinor += $adj->amount_minor;
                        } else {
                            $allowancesMinor += $adj->amount_minor;
                        }
                        if ($adj->is_taxable) {
                            $taxableAdditions += $adj->amount_minor;
                        }
                        $earningLines[] = ['label' => $adj->title.' ('.$adj->category.')', 'amount_minor' => $adj->amount_minor];
                    } else {
                        $otherDeductionsMinor += $adj->amount_minor;
                        $deductionLines[] = ['label' => $adj->title.' ('.$adj->category.')', 'amount_minor' => $adj->amount_minor];
                    }
                    if (! $adj->is_recurring && $adj->period_year === $year && $adj->period_month === $month) {
                        $appliedAdjustmentIds[] = $adj->id;
                    }
                }

                // Attendance & Approved Overtime integration (honoring Session Attendance Deduction Method)
                $empAtt = $attendanceByEmp->get($emp->id, collect());
                $presentDays = $empAtt->whereIn('status', ['P', 'L', 'HD'])->count();
                $absentDays = $empAtt->where('status', 'A')->count();
                $halfDays = $empAtt->where('status', 'HD')->count();
                $lateDays = $empAtt->where('status', 'L')->count();
                $latesPerDay = max(1, (int) ($emp->shift?->lates_per_deduction_day ?? $hrConfig->late_days_per_deduction ?? 3));
                $latePenaltyDays = intdiv($lateDays, $latesPerDay);
                $deductibleDays = $absentDays + $latePenaltyDays + ($halfDays * 0.5);

                // Count approved Unpaid Leave (LWP) days falling inside this payroll window
                $unpaidLeaveDays = 0.0;
                foreach ($unpaidLeavesByEmp->get($emp->id, collect()) as $lwp) {
                    if ($lwp->is_half_day) {
                        $unpaidLeaveDays += 0.5;
                    } else {
                        $lStart = $lwp->from_date->copy()->max($fromDate);
                        $lEnd = $lwp->to_date->copy()->min($toDate);
                        if ($lStart->lte($lEnd)) {
                            $unpaidLeaveDays += ($lStart->diffInDays($lEnd) + 1);
                        }
                    }
                }

                $applyAttDeduction = match ($deductionMethod) {
                    'NO' => false,
                    'ONLY' => in_array((int) $emp->id, $deductionEmpIds, true),
                    'EXCEPT' => ! in_array((int) $emp->id, $deductionEmpIds, true) && ! $emp->is_attendance_exempt,
                    default => ! $emp->is_attendance_exempt,
                };

                $perDayMinor = $baseMinor / $daysInMonth;
                $attPenaltyMinor = $applyAttDeduction ? (int) round($perDayMinor * $deductibleDays) : 0;
                $unpaidLeaveMinor = $unpaidLeaveDays > 0 ? (int) round($perDayMinor * $unpaidLeaveDays) : 0;
                $attendanceDeductionMinor = $attPenaltyMinor + $unpaidLeaveMinor;

                $approvedOtMins = (int) $empAtt->where('overtime_status', 'APPROVED')->sum('overtime_approved_minutes');
                $otMultiplier = (float) ($emp->shift?->ot_weekday_multiplier ?? 1.5);
                $shiftHours = max(1, ((int) ($emp->shift?->working_minutes ?? 540)) / 60);
                $hourlyMinor = $perDayMinor / $shiftHours;
                $overtimePayMinor = $approvedOtMins > 0 ? (int) round(($approvedOtMins / 60) * $hourlyMinor * $otMultiplier) : 0;

                if ($overtimePayMinor > 0) {
                    $earningLines[] = ['label' => "Approved Overtime ({$approvedOtMins}m @ {$otMultiplier}x)", 'amount_minor' => $overtimePayMinor];
                }
                if ($attPenaltyMinor > 0) {
                    $deductionLines[] = ['label' => "Attendance Deduction ({$absentDays}A, {$lateDays}L)", 'amount_minor' => $attPenaltyMinor];
                }
                if ($unpaidLeaveMinor > 0) {
                    $deductionLines[] = ['label' => "Unpaid Leave / LWP ({$unpaidLeaveDays}d)", 'amount_minor' => $unpaidLeaveMinor];
                }

                // Gross Salary (post attendance adjustment so GL Salaries Expense = earned compensation)
                $grossEarned = max(0, $baseMinor + $stipendMinor + $allowancesMinor + $fuelWelfareMinor + $bonusArrearsMinor + $overtimePayMinor - $attendanceDeductionMinor);
                if ($grossEarned <= 0) {
                    continue;
                }

                // Progressive FBR Income Tax
                $taxableMonthly = max(0, $baseMinor + $taxableAdditions + $overtimePayMinor - $attendanceDeductionMinor);
                $taxMinor = $this->taxCalculator->calculateMonthlyTaxMinor($emp, $taxableMonthly);
                if ($taxMinor > 0) {
                    $deductionLines[] = ['label' => 'Income Tax (FBR Slabs)', 'amount_minor' => $taxMinor];
                }

                // EOBI & Provident Fund
                $eobiMinor = $emp->eobi_enabled ? self::DEFAULT_EOBI_EMPLOYEE_MINOR : 0;
                if ($eobiMinor > 0) {
                    $deductionLines[] = ['label' => 'EOBI Contribution', 'amount_minor' => $eobiMinor];
                }

                $pfEmployeeMinor = ($emp->pf_enabled && $emp->pf_employee_percent > 0)
                    ? (int) round($baseMinor * ($emp->pf_employee_percent / 100))
                    : 0;
                $pfEmployerMinor = ($emp->pf_enabled && $emp->pf_employer_percent > 0)
                    ? (int) round($baseMinor * ($emp->pf_employer_percent / 100))
                    : 0;
                if ($pfEmployeeMinor > 0) {
                    $deductionLines[] = ['label' => "Provident Fund ({$emp->pf_employee_percent}%)", 'amount_minor' => $pfEmployeeMinor];
                }

                // Employee Loan installment (capped so net never goes negative)
                /** @var EmployeeLoan|null $loan */
                $loan = $activeLoans->get($emp->id, collect())->first();
                $nonLoanDeductions = min($grossEarned, $taxMinor + $eobiMinor + $pfEmployeeMinor + $otherDeductionsMinor);
                $headroom = max(0, $grossEarned - $nonLoanDeductions);
                $loanDeductionMinor = $loan ? min($loan->installment_minor, $loan->remaining_minor, $headroom) : 0;
                if ($loanDeductionMinor > 0) {
                    $lbl = $loan->loan_type === 'SALARY_ADVANCE'
                        ? "Salary Advance Recovery ({$loan->loan_number})"
                        : "Loan Installment ({$loan->loan_number})";
                    $deductionLines[] = ['label' => $lbl, 'amount_minor' => $loanDeductionMinor];
                }

                // Cap other deductions cleanly if total exceeds gross
                $totalStatutory = $taxMinor + $eobiMinor + $pfEmployeeMinor + $otherDeductionsMinor;
                if ($totalStatutory + $loanDeductionMinor > $grossEarned) {
                    $otherDeductionsMinor = max(0, $grossEarned - $loanDeductionMinor - $taxMinor - $eobiMinor - $pfEmployeeMinor);
                }

                $netMinor = max(0, $grossEarned - $loanDeductionMinor - $taxMinor - $eobiMinor - $pfEmployeeMinor - $otherDeductionsMinor);

                $totals['gross'] += $grossEarned;
                $totals['allowances'] += ($allowancesMinor + $fuelWelfareMinor);
                $totals['overtime'] += $overtimePayMinor;
                $totals['bonuses_arrears'] += $bonusArrearsMinor;
                $totals['attendance_ded'] += $attendanceDeductionMinor;
                $totals['loan_ded'] += $loanDeductionMinor;
                $totals['tax'] += $taxMinor;
                $totals['eobi'] += $eobiMinor;
                $totals['pf_emp'] += $pfEmployeeMinor;
                $totals['pf_er'] += $pfEmployerMinor;
                $totals['other_ded'] += $otherDeductionsMinor;
                $totals['net'] += $netMinor;

                $prepared[] = [
                    'employee_id' => $emp->id,
                    'employee_loan_id' => $loanDeductionMinor > 0 ? $loan?->id : null,
                    'base_salary_minor' => $baseMinor,
                    'stipend_minor' => $stipendMinor,
                    'allowances_minor' => $allowancesMinor,
                    'fuel_welfare_minor' => $fuelWelfareMinor,
                    'bonus_arrears_minor' => $bonusArrearsMinor,
                    'overtime_minutes' => $approvedOtMins,
                    'overtime_pay_minor' => $overtimePayMinor,
                    'gross_salary_minor' => $grossEarned,
                    'absent_days' => $absentDays,
                    'late_days' => $lateDays,
                    'attendance_deduction_minor' => $attendanceDeductionMinor,
                    'loan_deduction_minor' => $loanDeductionMinor,
                    'tax_deduction_minor' => $taxMinor,
                    'eobi_deduction_minor' => $eobiMinor,
                    'pf_employee_minor' => $pfEmployeeMinor,
                    'pf_employer_minor' => $pfEmployerMinor,
                    'other_deductions_minor' => $otherDeductionsMinor,
                    'net_salary_minor' => $netMinor,
                    'payout_status' => 'PENDING',
                    'payment_mode' => $emp->payment_mode ?: 'BANK',
                    'breakdown_json' => [
                        'earnings' => $earningLines,
                        'deductions' => $deductionLines,
                        'days_in_month' => $daysInMonth,
                        'present_days' => $presentDays,
                        'absent_days' => $absentDays,
                        'late_days' => $lateDays,
                        'half_days' => $halfDays,
                        'deductible_days' => $deductibleDays,
                        'approved_ot_minutes' => $approvedOtMins,
                    ],
                ];
            }

            if (empty($prepared)) {
                throw ValidationException::withMessages(['items' => 'No active employees have a positive base salary or stipend.']);
            }

            $run = PayrollRun::create([
                'payroll_session_id' => $session->id,
                'run_number' => Numbers::next('PAY', $postingDate),
                'period_year' => $year,
                'period_month' => $month,
                'posting_date' => $postingDate,
                'status' => 'DRAFT',
                'stage' => 'GENERATED',
                'total_gross_minor' => $totals['gross'],
                'total_allowances_minor' => $totals['allowances'],
                'total_overtime_minor' => $totals['overtime'],
                'total_bonuses_arrears_minor' => $totals['bonuses_arrears'],
                'total_attendance_deduction_minor' => $totals['attendance_ded'],
                'total_loan_deduction_minor' => $totals['loan_ded'],
                'total_tax_minor' => $totals['tax'],
                'total_eobi_minor' => $totals['eobi'],
                'total_pf_employee_minor' => $totals['pf_emp'],
                'total_pf_employer_minor' => $totals['pf_er'],
                'total_other_deductions_minor' => $totals['other_ded'],
                'total_net_payable_minor' => $totals['net'],
                'total_held_minor' => 0,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $itemRow) {
                $run->items()->create($itemRow);
            }

            if (! empty($appliedAdjustmentIds)) {
                HrPayrollAdjustment::whereIn('id', $appliedAdjustmentIds)->update(['applied_payroll_run_id' => $run->id]);
            }

            return $run->fresh(['items.employee.department:id,code,name', 'items.employee.designationRef:id,title', 'items.employeeLoan']);
        });
    }

    /**
     * STAGE 1 -> STAGE 2: Proceed generated salaries to HR Approval queue (GENERATED -> HR_PENDING).
     */
    public function proceedToHrReview(PayrollRun $run, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->stage !== 'GENERATED') {
                throw ValidationException::withMessages(['stage' => 'Only a GENERATED (Stage 1) payroll run can proceed to HR Approval.']);
            }

            $locked->update(['stage' => 'HR_PENDING']);

            return $locked->fresh(['items.employee', 'payrollSession:id,code,name,status,is_active']);
        });
    }

    /**
     * Revert an unposted payroll run back one stage (HR_PENDING -> GENERATED, HR_APPROVED -> HR_PENDING).
     */
    public function revertStage(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->gl_transaction_id !== null) {
                throw ValidationException::withMessages(['stage' => 'Finance-posted payroll runs cannot be sent back; reverse the run instead.']);
            }

            if ($locked->stage === 'HR_PENDING') {
                $locked->update(['stage' => 'GENERATED']);
            } elseif ($locked->stage === 'HR_APPROVED') {
                $locked->update([
                    'stage' => 'HR_PENDING',
                    'hr_approved_by' => null,
                    'hr_approved_at' => null,
                ]);
            } else {
                throw ValidationException::withMessages(['stage' => 'Only HR_PENDING or HR_APPROVED runs can be returned to the previous phase.']);
            }

            return $locked->fresh(['items.employee']);
        });
    }

    /**
     * STAGE 1 Inline Edit: Adjust deduction days, overtime minutes, or Hold/Ready status on a GENERATED item,
     * recalculating attendance deduction, overtime pay, gross, FBR tax, net payable, and parent PayrollRun totals.
     */
    public function updateStageOneItem(PayrollItem $item, array $data): PayrollItem
    {
        return DB::transaction(function () use ($item, $data) {
            $locked = PayrollItem::query()->with(['payrollRun', 'employee.shift', 'employeeLoan'])->lockForUpdate()->findOrFail($item->id);
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($locked->payroll_run_id);

            if ($run->stage !== 'GENERATED') {
                throw ValidationException::withMessages(['stage' => 'Attendance deduction and overtime edits are only permitted in Stage 1 (Salary Generation).']);
            }

            $emp = $locked->employee;
            $breakdown = is_array($locked->breakdown_json) ? $locked->breakdown_json : [];
            $daysInMonth = max(28, (int) ($breakdown['days_in_month'] ?? 30));
            $baseMinor = (int) $locked->base_salary_minor;
            $perDayMinor = $baseMinor / $daysInMonth;

            $deductibleDays = array_key_exists('deductible_days', $data)
                ? max(0.0, (float) $data['deductible_days'])
                : (float) ($breakdown['deductible_days'] ?? $locked->absent_days);

            $overtimeMinutes = array_key_exists('overtime_minutes', $data)
                ? max(0, (int) $data['overtime_minutes'])
                : (int) $locked->overtime_minutes;

            $attDedMinor = array_key_exists('attendance_deduction_minor', $data)
                ? max(0, (int) $data['attendance_deduction_minor'])
                : (int) round($perDayMinor * $deductibleDays);

            $otMultiplier = (float) ($emp?->shift?->ot_weekday_multiplier ?? 1.5);
            $shiftHours = max(1, ((int) ($emp?->shift?->working_minutes ?? 540)) / 60);
            $hourlyMinor = $perDayMinor / $shiftHours;
            $otPayMinor = array_key_exists('overtime_pay_minor', $data)
                ? max(0, (int) $data['overtime_pay_minor'])
                : ($overtimeMinutes > 0 ? (int) round(($overtimeMinutes / 60) * $hourlyMinor * $otMultiplier) : 0);

            $grossEarned = max(
                0,
                $baseMinor
                + (int) $locked->stipend_minor
                + (int) $locked->allowances_minor
                + (int) $locked->fuel_welfare_minor
                + (int) $locked->bonus_arrears_minor
                + $otPayMinor
                - $attDedMinor
            );

            // Recompute FBR tax cleanly
            $taxableMonthly = max(0, $baseMinor + (int) $locked->allowances_minor + (int) $locked->bonus_arrears_minor + $otPayMinor - $attDedMinor);
            $taxMinor = $emp ? $this->taxCalculator->calculateMonthlyTaxMinor($emp, $taxableMonthly) : (int) $locked->tax_deduction_minor;

            $eobiMinor = (int) $locked->eobi_deduction_minor;
            $pfEmpMinor = (int) $locked->pf_employee_minor;
            $otherDedMinor = (int) $locked->other_deductions_minor;

            // Keep loan deduction capped within headroom
            $nonLoan = min($grossEarned, $taxMinor + $eobiMinor + $pfEmpMinor + $otherDedMinor);
            $headroom = max(0, $grossEarned - $nonLoan);
            $loanDedMinor = min((int) $locked->loan_deduction_minor, $headroom);
            if ($taxMinor + $eobiMinor + $pfEmpMinor + $otherDedMinor + $loanDedMinor > $grossEarned) {
                $otherDedMinor = max(0, $grossEarned - $loanDedMinor - $taxMinor - $eobiMinor - $pfEmpMinor);
            }
            $netMinor = max(0, $grossEarned - $loanDedMinor - $taxMinor - $eobiMinor - $pfEmpMinor - $otherDedMinor);

            $payoutStatus = $locked->payout_status;
            $holdReason = $locked->hold_reason;
            if (array_key_exists('hold', $data)) {
                $payoutStatus = $data['hold'] ? 'HELD' : 'PENDING';
                $holdReason = $data['hold'] ? ($data['hold_reason'] ?? $holdReason ?? 'Held during Stage 1 review') : null;
            }

            $breakdown['deductible_days'] = $deductibleDays;
            $breakdown['approved_ot_minutes'] = $overtimeMinutes;
            $breakdown = $this->rebuildItemBreakdown(
                $breakdown,
                (int) $locked->base_salary_minor,
                (int) $locked->stipend_minor,
                (int) $locked->allowances_minor,
                (int) $locked->fuel_welfare_minor,
                (int) $locked->bonus_arrears_minor,
                $otPayMinor,
                $attDedMinor,
                $taxMinor,
                (int) $locked->eobi_deduction_minor,
                (int) $locked->pf_employee_minor,
                $loanDedMinor,
                $otherDedMinor
            );

            $locked->update([
                'overtime_minutes' => $overtimeMinutes,
                'overtime_pay_minor' => $otPayMinor,
                'attendance_deduction_minor' => $attDedMinor,
                'gross_salary_minor' => $grossEarned,
                'tax_deduction_minor' => $taxMinor,
                'loan_deduction_minor' => $loanDedMinor,
                'other_deductions_minor' => $otherDedMinor,
                'net_salary_minor' => $netMinor,
                'payout_status' => $payoutStatus,
                'hold_reason' => $holdReason,
                'breakdown_json' => $breakdown,
            ]);

            $this->recalculateRunTotals($run);

            return $locked->fresh(['employee.department:id,code,name', 'employee.designationRef:id,title', 'payrollRun']);
        });
    }

    /**
     * STAGE 2 -> STAGE 3: HR Approval (verifies generated payroll before Finance GL posting).
     * Accepts both HR_PENDING (standard 5-stage flow) and GENERATED (direct backward compatibility).
     */
    public function hrApproveRun(PayrollRun $run, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $userId) {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->id);
            if (! in_array($locked->stage, ['GENERATED', 'HR_PENDING'], true)) {
                throw ValidationException::withMessages(['stage' => 'Only a GENERATED or HR_PENDING payroll run can be HR-approved.']);
            }

            $locked->update([
                'stage' => 'HR_APPROVED',
                'hr_approved_by' => $userId,
                'hr_approved_at' => now(),
            ]);

            return $locked->fresh(['items.employee', 'hrApprover:id,name']);
        });
    }

    /**
     * STAGE 3 Finance Sync (mirrors SAG-ERP Apply Inst/Fines & Apply Arrears/Allowances):
     * Re-syncs approved pay components and active loans/advances onto an HR_APPROVED run before GL posting.
     */
    public function syncFinanceAdjustments(PayrollRun $run): PayrollRun
    {
        return DB::transaction(function () use ($run) {
            $locked = PayrollRun::query()->with(['items.employee'])->lockForUpdate()->findOrFail($run->id);
            if ($locked->gl_transaction_id !== null || ! in_array($locked->stage, ['GENERATED', 'HR_PENDING', 'HR_APPROVED'], true)) {
                throw ValidationException::withMessages(['stage' => 'Only unposted payroll runs can re-sync pay components and loan installments.']);
            }

            $year = (int) $locked->period_year;
            $month = (int) $locked->period_month;
            $empIds = $locked->items->pluck('employee_id')->all();

            // Release previously reserved one-off adjustments so fresh ones can bind cleanly
            HrPayrollAdjustment::where('applied_payroll_run_id', $locked->id)
                ->where('status', 'APPROVED')
                ->update(['applied_payroll_run_id' => null]);

            $adjustmentsByEmp = HrPayrollAdjustment::whereIn('employee_id', $empIds)
                ->where('status', 'APPROVED')
                ->where(function ($q) use ($year, $month) {
                    $q->where(fn ($sub) => $sub->where('period_year', $year)->where('period_month', $month))
                        ->orWhere(fn ($sub) => $sub->where('is_recurring', true)
                            ->where(fn ($dt) => $dt->where('period_year', '<', $year)
                                ->orWhere(fn ($same) => $same->where('period_year', $year)->where('period_month', '<=', $month))));
                })
                ->get()
                ->groupBy('employee_id');

            $activeLoans = EmployeeLoan::query()
                ->whereIn('employee_id', $empIds)
                ->where('status', 'ACTIVE')
                ->where('remaining_minor', '>', 0)
                ->whereIn('repayment_mode', ['SALARY', 'BOTH'])
                ->where(function ($q) use ($year, $month) {
                    $q->whereNull('target_period_year')
                        ->orWhere('target_period_year', '<', $year)
                        ->orWhere(fn ($same) => $same->where('target_period_year', $year)->where('target_period_month', '<=', $month));
                })
                ->orderByRaw("CASE WHEN loan_type = 'SALARY_ADVANCE' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->get()
                ->groupBy('employee_id');

            $appliedAdjustmentIds = [];

            foreach ($locked->items as $item) {
                $emp = $item->employee;
                $empAdjs = $adjustmentsByEmp->get($item->employee_id, collect());

                $allowancesMinor = 0;
                $fuelWelfareMinor = 0;
                $bonusArrearsMinor = 0;
                $otherDeductionsMinor = 0;
                $taxableAdditions = 0;

                foreach ($empAdjs as $adj) {
                    if ($adj->direction === 'EARNING') {
                        if (in_array($adj->category, ['FUEL', 'WELFARE'], true)) {
                            $fuelWelfareMinor += $adj->amount_minor;
                        } elseif (in_array($adj->category, ['BONUS', 'ARREARS'], true)) {
                            $bonusArrearsMinor += $adj->amount_minor;
                        } else {
                            $allowancesMinor += $adj->amount_minor;
                        }
                        if ($adj->is_taxable) {
                            $taxableAdditions += $adj->amount_minor;
                        }
                    } else {
                        $otherDeductionsMinor += $adj->amount_minor;
                    }
                    if (! $adj->is_recurring && $adj->period_year === $year && $adj->period_month === $month) {
                        $appliedAdjustmentIds[] = $adj->id;
                    }
                }

                $grossEarned = max(
                    0,
                    (int) $item->base_salary_minor
                    + (int) $item->stipend_minor
                    + $allowancesMinor
                    + $fuelWelfareMinor
                    + $bonusArrearsMinor
                    + (int) $item->overtime_pay_minor
                    - (int) $item->attendance_deduction_minor
                );

                $taxableMonthly = max(0, (int) $item->base_salary_minor + $taxableAdditions + (int) $item->overtime_pay_minor - (int) $item->attendance_deduction_minor);
                $taxMinor = $emp ? $this->taxCalculator->calculateMonthlyTaxMinor($emp, $taxableMonthly) : (int) $item->tax_deduction_minor;

                $eobiMinor = (int) $item->eobi_deduction_minor;
                $pfEmpMinor = (int) $item->pf_employee_minor;

                /** @var EmployeeLoan|null $loan */
                $loan = $activeLoans->get($item->employee_id, collect())->first();
                $nonLoan = min($grossEarned, $taxMinor + $eobiMinor + $pfEmpMinor + $otherDeductionsMinor);
                $headroom = max(0, $grossEarned - $nonLoan);
                $loanDedMinor = $loan ? min($loan->installment_minor, $loan->remaining_minor, $headroom) : 0;

                if ($taxMinor + $eobiMinor + $pfEmpMinor + $otherDeductionsMinor + $loanDedMinor > $grossEarned) {
                    $otherDeductionsMinor = max(0, $grossEarned - $loanDedMinor - $taxMinor - $eobiMinor - $pfEmpMinor);
                }

                $netMinor = max(0, $grossEarned - $loanDedMinor - $taxMinor - $eobiMinor - $pfEmpMinor - $otherDeductionsMinor);

                $updatedBreakdown = $this->rebuildItemBreakdown(
                    is_array($item->breakdown_json) ? $item->breakdown_json : [],
                    (int) $item->base_salary_minor,
                    (int) $item->stipend_minor,
                    $allowancesMinor,
                    $fuelWelfareMinor,
                    $bonusArrearsMinor,
                    (int) $item->overtime_pay_minor,
                    (int) $item->attendance_deduction_minor,
                    $taxMinor,
                    $eobiMinor,
                    $pfEmpMinor,
                    $loanDedMinor,
                    $otherDeductionsMinor
                );

                $item->update([
                    'employee_loan_id' => $loanDedMinor > 0 ? $loan?->id : null,
                    'allowances_minor' => $allowancesMinor,
                    'fuel_welfare_minor' => $fuelWelfareMinor,
                    'bonus_arrears_minor' => $bonusArrearsMinor,
                    'gross_salary_minor' => $grossEarned,
                    'loan_deduction_minor' => $loanDedMinor,
                    'tax_deduction_minor' => $taxMinor,
                    'other_deductions_minor' => $otherDeductionsMinor,
                    'net_salary_minor' => $netMinor,
                    'breakdown_json' => $updatedBreakdown,
                ]);
            }

            if (! empty($appliedAdjustmentIds)) {
                HrPayrollAdjustment::whereIn('id', $appliedAdjustmentIds)->update(['applied_payroll_run_id' => $locked->id]);
            }

            $this->recalculateRunTotals($locked);

            return $locked->fresh(['items.employee.department:id,code,name', 'items.employee.designationRef:id,title', 'items.employeeLoan']);
        });
    }

    private function recalculateRunTotals(PayrollRun $run): void
    {
        $items = PayrollItem::where('payroll_run_id', $run->id)->get();
        $run->update([
            'total_gross_minor' => (int) $items->sum('gross_salary_minor'),
            'total_allowances_minor' => (int) $items->sum(fn ($i) => $i->allowances_minor + $i->fuel_welfare_minor),
            'total_overtime_minor' => (int) $items->sum('overtime_pay_minor'),
            'total_bonuses_arrears_minor' => (int) $items->sum('bonus_arrears_minor'),
            'total_attendance_deduction_minor' => (int) $items->sum('attendance_deduction_minor'),
            'total_loan_deduction_minor' => (int) $items->sum('loan_deduction_minor'),
            'total_tax_minor' => (int) $items->sum('tax_deduction_minor'),
            'total_eobi_minor' => (int) $items->sum('eobi_deduction_minor'),
            'total_pf_employee_minor' => (int) $items->sum('pf_employee_minor'),
            'total_pf_employer_minor' => (int) $items->sum('pf_employer_minor'),
            'total_other_deductions_minor' => (int) $items->sum('other_deductions_minor'),
            'total_net_payable_minor' => (int) $items->sum('net_salary_minor'),
            'total_held_minor' => (int) $items->where('payout_status', 'HELD')->sum('net_salary_minor'),
        ]);
    }

    /**
     * STAGE 3: Finance Approval -> deducts employee loans & posts immutable GL accrual journal!
     */
    public function financeApproveRun(PayrollRun $run, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = PayrollRun::query()->with('items')->lockForUpdate()->findOrFail($run->id);

            if (! in_array($locked->stage, ['GENERATED', 'HR_PENDING', 'HR_APPROVED'], true)) {
                throw ValidationException::withMessages(['stage' => 'Only a GENERATED, HR_PENDING, or HR_APPROVED payroll run can receive Finance approval.']);
            }

            // Deduct employee loan/advance installments under lock & log PAYROLL repayment ledger rows
            $repaymentRowsToLink = [];
            $itemTotalsAdjusted = false;
            foreach ($locked->items->sortBy('employee_loan_id') as $item) {
                if ($item->employee_loan_id && $item->loan_deduction_minor > 0) {
                    $loan = EmployeeLoan::query()->lockForUpdate()->findOrFail($item->employee_loan_id);
                    $actualDed = min($item->loan_deduction_minor, $loan->remaining_minor);

                    // Sync clamped loan deduction back to PayrollItem so GL EMPLOYEE_LOANS_RECEIVABLE matches 1:1
                    if ($actualDed !== (int) $item->loan_deduction_minor) {
                        $newNet = max(
                            0,
                            (int) $item->gross_salary_minor
                            - $actualDed
                            - (int) $item->tax_deduction_minor
                            - (int) $item->eobi_deduction_minor
                            - (int) $item->pf_employee_minor
                            - (int) $item->other_deductions_minor
                        );
                        $item->update([
                            'loan_deduction_minor' => $actualDed,
                            'net_salary_minor' => $newNet,
                            'employee_loan_id' => $actualDed > 0 ? $loan->id : null,
                        ]);
                        $itemTotalsAdjusted = true;
                    }

                    if ($actualDed <= 0) {
                        continue;
                    }

                    $remaining = max(0, $loan->remaining_minor - $actualDed);
                    $loan->update([
                        'remaining_minor' => $remaining,
                        'total_repaid_minor' => $loan->total_repaid_minor + $actualDed,
                        'status' => $remaining === 0 ? 'SETTLED' : 'ACTIVE',
                    ]);
                    $repaymentRowsToLink[] = EmployeeLoanRepayment::create([
                        'payroll_session_id' => $locked->payroll_session_id,
                        'employee_loan_id' => $loan->id,
                        'employee_id' => $loan->employee_id,
                        'repayment_number' => Numbers::next('LRP', $locked->posting_date->toDateString()),
                        'source' => 'PAYROLL',
                        'payroll_run_id' => $locked->id,
                        'payroll_item_id' => $item->id,
                        'repayment_date' => $locked->posting_date->toDateString(),
                        'amount_minor' => $actualDed,
                        'payment_method' => 'salary_deduction',
                        'reference_number' => $locked->run_number,
                        'status' => 'POSTED',
                        'notes' => "Deducted via payroll {$locked->run_number}",
                        'created_by' => $userId,
                    ]);
                }
            }

            if ($itemTotalsAdjusted) {
                $this->recalculateRunTotals($locked);
                $locked->load('items');
            }

            HrPayrollAdjustment::where('applied_payroll_run_id', $locked->id)
                ->where('is_recurring', false)
                ->update(['status' => 'APPLIED']);

            $locked->update([
                'status' => 'POSTED',
                'stage' => 'FINANCE_APPROVED',
                'hr_approved_by' => $locked->hr_approved_by ?? $userId,
                'hr_approved_at' => $locked->hr_approved_at ?? now(),
                'finance_approved_by' => $userId,
                'finance_approved_at' => now(),
            ]);

            Event::dispatch(new PayrollPosted($locked, $userId));

            $locked->refresh();
            if ($locked->gl_transaction_id && count($repaymentRowsToLink) > 0) {
                EmployeeLoanRepayment::whereIn('id', array_map(fn ($r) => $r->id, $repaymentRowsToLink))
                    ->update(['gl_transaction_id' => $locked->gl_transaction_id]);
            }

            return $locked->fresh(['items.employee', 'glTransaction.entries.account', 'hrApprover:id,name', 'financeApprover:id,name']);
        });
    }

    /**
     * STAGE 4: Distribute non-held salaries (All, Bank-only, or Cash-only) and post balanced GL payout.
     * Any HELD items remain cleanly queued in Stage 5 (Pending / Held Salaries).
     */
    public function distributeRun(PayrollRun $run, string $paymentMethod, string $paymentDate, int $userId, ?string $paymentModeFilter = null): PayrollRun
    {
        return DB::transaction(function () use ($run, $paymentMethod, $paymentDate, $userId, $paymentModeFilter) {
            app(FinancialYearService::class)->lockActive();
            $locked = PayrollRun::query()->with('items')->lockForUpdate()->findOrFail($run->id);

            if (! in_array($locked->status, ['POSTED', 'PAID'], true) || ! in_array($locked->stage, ['FINANCE_APPROVED', 'DISTRIBUTED'], true)) {
                throw ValidationException::withMessages(['status' => 'Only a Finance-approved (POSTED) payroll run can be distributed.']);
            }

            $filter = $paymentModeFilter ? strtoupper(trim($paymentModeFilter)) : null;
            if ($filter && ! in_array($filter, ['ALL', 'BANK', 'CASH'], true)) {
                throw ValidationException::withMessages(['payment_mode_filter' => 'Invalid payment mode filter.']);
            }
            if ($filter === 'ALL') {
                $filter = null;
            }

            $allPending = $locked->items->where('payout_status', 'PENDING')->filter(fn ($i) => $i->net_salary_minor > 0);
            $payableItems = $filter
                ? $allPending->filter(fn ($i) => strtoupper((string) $i->payment_mode) === $filter)
                : $allPending;

            $hasAlreadyDistributed = $locked->items->contains(fn ($i) => $i->payout_status === 'DISTRIBUTED');

            if ($payableItems->isNotEmpty()) {
                if ($filter === null && ! $hasAlreadyDistributed) {
                    // Full single-batch distribution (uses standard PayrollPaid event & idempotency key)
                    Event::dispatch(new PayrollPaid($locked, $paymentMethod, $paymentDate, $userId));
                    foreach ($payableItems as $item) {
                        $item->update([
                            'payout_status' => 'DISTRIBUTED',
                            'distributed_at' => now(),
                            'distributed_reference' => strtoupper($paymentMethod).'-'.$locked->run_number,
                        ]);
                    }
                } else {
                    // Channel-split distribution (BANK vs CASH, or remaining pending items)
                    $disburseMinor = (int) $payableItems->sum('net_salary_minor');
                    $channelKey = $filter ? strtolower($filter) : 'remaining';
                    $paymentTag = SystemAccountTag::forPaymentMethod($paymentMethod);
                    $itemBatchHash = substr(md5(implode(',', $payableItems->pluck('id')->sort()->all())), 0, 10);
                    $builder = JournalEntryBuilder::forEvent(
                        eventType: 'PAYROLL_PAID',
                        postingDate: $paymentDate,
                        idempotencyKey: "payroll_run:{$locked->id}:pay:{$channelKey}:{$itemBatchHash}:v1",
                        createdBy: $userId,
                    )
                        ->channel(PostingChannel::SYSTEM)
                        ->source('payroll_run', $locked->id)
                        ->description("Payroll {$channelKey} disbursement for {$locked->run_number}")
                        ->auditSnapshot([
                            'run_number' => $locked->run_number,
                            'channel' => $channelKey,
                            'payment_method' => $paymentMethod,
                            'disbursed_minor' => $disburseMinor,
                            'employee_count' => $payableItems->count(),
                        ]);

                    foreach ($payableItems as $item) {
                        $builder->debit(
                            SystemAccountTag::NET_SALARY_PAYABLE,
                            $item->net_salary_minor,
                            SubledgerType::EMPLOYEE,
                            $item->employee_id,
                            "Salary {$channelKey} payout ({$locked->run_number})",
                        );
                    }

                    $builder->credit(
                        $paymentTag,
                        $disburseMinor,
                        null,
                        null,
                        "Payroll {$channelKey} bank/cash payout ({$locked->run_number})",
                    );

                    $tx = $this->accounting->post($builder);
                    if (! $locked->payment_gl_transaction_id) {
                        $locked->update(['payment_gl_transaction_id' => $tx->id]);
                    }

                    foreach ($payableItems as $item) {
                        $item->update([
                            'payout_status' => 'DISTRIBUTED',
                            'distributed_at' => now(),
                            'distributed_reference' => strtoupper($filter ?: $paymentMethod).'-'.$locked->run_number,
                            'release_gl_transaction_id' => $tx->id,
                        ]);
                    }
                }
            } elseif ($locked->status === 'PAID') {
                throw ValidationException::withMessages(['status' => 'No pending salaries remain to distribute for this channel.']);
            }

            $remainingPending = PayrollItem::where('payroll_run_id', $locked->id)
                ->where('payout_status', 'PENDING')
                ->where('net_salary_minor', '>', 0)
                ->count();
            $heldMinor = (int) PayrollItem::where('payroll_run_id', $locked->id)
                ->where('payout_status', 'HELD')
                ->sum('net_salary_minor');

            if ($remainingPending === 0) {
                $locked->update([
                    'status' => 'PAID',
                    'stage' => 'DISTRIBUTED',
                    'total_held_minor' => $heldMinor,
                    'distributed_by' => $userId,
                    'distributed_at' => now(),
                ]);
            } else {
                $locked->update(['total_held_minor' => $heldMinor]);
            }

            return $locked->fresh(['items.employee', 'glTransaction', 'paymentGlTransaction.entries.account']);
        });
    }

    /**
     * Hold or Unhold an individual employee's salary before distribution (Stage 1-3).
     */
    public function toggleHoldItem(PayrollItem $item, bool $hold, ?string $reason): PayrollItem
    {
        return DB::transaction(function () use ($item, $hold, $reason) {
            $locked = PayrollItem::query()->with('payrollRun')->lockForUpdate()->findOrFail($item->id);
            if ($locked->payout_status === 'DISTRIBUTED') {
                throw ValidationException::withMessages(['payout_status' => 'This salary has already been distributed.']);
            }

            $locked->update([
                'payout_status' => $hold ? 'HELD' : 'PENDING',
                'hold_reason' => $hold ? ($reason ?: 'Held by HR/Finance pending review') : null,
            ]);

            $heldSum = (int) PayrollItem::where('payroll_run_id', $locked->payroll_run_id)
                ->where('payout_status', 'HELD')
                ->sum('net_salary_minor');
            $locked->payrollRun->update(['total_held_minor' => $heldSum]);

            return $locked->fresh(['employee', 'payrollRun']);
        });
    }

    /**
     * STAGE 5: Release a single HELD/Pending salary and post its exact GL disbursement!
     */
    public function releaseHeldItem(PayrollItem $item, string $paymentMethod, string $paymentDate, ?string $reference, int $userId): PayrollItem
    {
        return DB::transaction(function () use ($item, $paymentMethod, $paymentDate, $reference, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = PayrollItem::query()->with(['payrollRun', 'employee'])->lockForUpdate()->findOrFail($item->id);

            if ($locked->payout_status !== 'HELD') {
                throw ValidationException::withMessages(['payout_status' => 'Only a HELD salary item can be released.']);
            }
            if (! in_array($locked->payrollRun->status, ['POSTED', 'PAID'], true)) {
                throw ValidationException::withMessages(['payroll_run' => 'Parent payroll run must be Finance-approved before releasing held salaries.']);
            }

            if ($locked->net_salary_minor > 0) {
                $paymentTag = SystemAccountTag::forPaymentMethod($paymentMethod);
                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'PAYROLL_HELD_RELEASED',
                    postingDate: $paymentDate,
                    idempotencyKey: "payroll_item:{$locked->id}:release:v1",
                    createdBy: $userId,
                )
                    ->channel(PostingChannel::SYSTEM)
                    ->source('payroll_item', $locked->id)
                    ->description("Held salary released for {$locked->employee->name} ({$locked->payrollRun->run_number})")
                    ->auditSnapshot([
                        'run_number' => $locked->payrollRun->run_number,
                        'employee_id' => $locked->employee_id,
                        'payment_method' => $paymentMethod,
                        'net_salary_minor' => $locked->net_salary_minor,
                    ])
                    ->debit(
                        SystemAccountTag::NET_SALARY_PAYABLE,
                        $locked->net_salary_minor,
                        SubledgerType::EMPLOYEE,
                        $locked->employee_id,
                        "Held salary payout ({$locked->payrollRun->run_number})"
                    )
                    ->credit(
                        $paymentTag,
                        $locked->net_salary_minor,
                        null,
                        null,
                        "Held salary bank/cash payout ({$locked->employee->employee_code})"
                    );

                $tx = $this->accounting->post($builder);
                $locked->release_gl_transaction_id = $tx->id;
            }

            $locked->payout_status = 'DISTRIBUTED';
            $locked->distributed_at = now();
            $locked->distributed_reference = $reference ?: ('REL-'.strtoupper($paymentMethod).'-'.$locked->id);
            $locked->save();

            $heldSum = (int) PayrollItem::where('payroll_run_id', $locked->payroll_run_id)
                ->where('payout_status', 'HELD')
                ->sum('net_salary_minor');
            $locked->payrollRun->update(['total_held_minor' => $heldSum]);

            return $locked->fresh(['employee', 'payrollRun', 'releaseGlTransaction']);
        });
    }

    public function deleteDraftRun(PayrollRun $run): void
    {
        DB::transaction(function () use ($run) {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($locked->gl_transaction_id !== null || ! in_array($locked->stage, ['GENERATED', 'HR_PENDING', 'HR_APPROVED'], true)) {
                throw ValidationException::withMessages(['status' => 'Only unposted draft runs (Generated / HR Review / HR Approved) can be deleted. Finance-posted runs must be reversed.']);
            }
            HrPayrollAdjustment::where('applied_payroll_run_id', $locked->id)->update(['applied_payroll_run_id' => null]);
            $locked->delete();
        });
    }

    /**
     * Direct single-step payroll posting (kept 100% backward-compatible with existing GL API & tests).
     */
    public function postRun(array $data, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();

            $itemsInput = collect($data['items'])->sortBy('employee_id')->values();
            $employeeIds = $itemsInput->pluck('employee_id')->unique()->sort()->values()->all();
            $employees = Employee::whereIn('id', $employeeIds)->where('is_active', true)->get()->keyBy('id');

            $activeLoans = EmployeeLoan::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('status', 'ACTIVE')
                ->where('remaining_minor', '>', 0)
                ->whereIn('repayment_mode', ['SALARY', 'BOTH'])
                ->orderByRaw("CASE WHEN loan_type = 'SALARY_ADVANCE' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('employee_id');

            $totalGross = 0;
            $totalDeduction = 0;
            $totalNet = 0;
            $prepared = [];

            foreach ($itemsInput as $index => $row) {
                /** @var Employee|null $employee */
                $employee = $employees->get($row['employee_id']);
                if (! $employee) {
                    throw ValidationException::withMessages(["items.{$index}.employee_id" => 'Active employee not found.']);
                }

                $grossMinor = isset($row['gross_salary_minor'])
                    ? (int) $row['gross_salary_minor']
                    : (isset($row['gross_salary']) ? Money::fromDecimal($row['gross_salary'])->minor : $employee->base_salary_minor);

                if ($grossMinor <= 0) {
                    throw ValidationException::withMessages(["items.{$index}.gross_salary" => 'Gross salary must be positive.']);
                }

                /** @var EmployeeLoan|null $loan */
                $loan = null;
                if (! empty($row['employee_loan_id'])) {
                    $loan = $activeLoans->get($employee->id, collect())->firstWhere('id', (int) $row['employee_loan_id']);
                } else {
                    $loan = $activeLoans->get($employee->id, collect())->first();
                }

                $deductionMinor = 0;
                if ($loan && ($row['deduct_loan'] ?? true)) {
                    $requested = isset($row['loan_deduction_minor'])
                        ? (int) $row['loan_deduction_minor']
                        : (isset($row['loan_deduction']) ? Money::fromDecimal($row['loan_deduction'])->minor : $loan->installment_minor);
                    $deductionMinor = max(0, min($requested, $loan->remaining_minor, $grossMinor));
                }

                $netMinor = $grossMinor - $deductionMinor;

                $totalGross += $grossMinor;
                $totalDeduction += $deductionMinor;
                $totalNet += $netMinor;

                $prepared[] = [
                    'employee_id' => $employee->id,
                    'loan' => $deductionMinor > 0 ? $loan : null,
                    'gross_salary_minor' => $grossMinor,
                    'loan_deduction_minor' => $deductionMinor,
                    'net_salary_minor' => $netMinor,
                ];
            }

            $postSession = $this->sessions->resolve(
                ! empty($data['payroll_session_id']) ? (int) $data['payroll_session_id'] : null,
                (int) $data['period_year'],
                (int) $data['period_month'],
                $userId,
            );

            $run = PayrollRun::create([
                'payroll_session_id' => $postSession->id,
                'run_number' => Numbers::next('PAY', $data['posting_date']),
                'period_year' => (int) $data['period_year'],
                'period_month' => (int) $data['period_month'],
                'posting_date' => $data['posting_date'],
                'status' => 'POSTED',
                'stage' => 'FINANCE_APPROVED',
                'total_gross_minor' => $totalGross,
                'total_loan_deduction_minor' => $totalDeduction,
                'total_net_payable_minor' => $totalNet,
                'created_by' => $userId,
                'hr_approved_by' => $userId,
                'hr_approved_at' => now(),
                'finance_approved_by' => $userId,
                'finance_approved_at' => now(),
            ]);

            foreach ($prepared as $entry) {
                /** @var EmployeeLoan|null $loan */
                $loan = $entry['loan'];
                $createdItem = $run->items()->create([
                    'employee_id' => $entry['employee_id'],
                    'employee_loan_id' => $loan?->id,
                    'base_salary_minor' => $entry['gross_salary_minor'],
                    'gross_salary_minor' => $entry['gross_salary_minor'],
                    'loan_deduction_minor' => $entry['loan_deduction_minor'],
                    'net_salary_minor' => $entry['net_salary_minor'],
                    'payout_status' => 'PENDING',
                ]);

                if ($loan && $entry['loan_deduction_minor'] > 0) {
                    $remaining = max(0, $loan->remaining_minor - $entry['loan_deduction_minor']);
                    $loan->update([
                        'remaining_minor' => $remaining,
                        'total_repaid_minor' => $loan->total_repaid_minor + $entry['loan_deduction_minor'],
                        'status' => $remaining === 0 ? 'SETTLED' : 'ACTIVE',
                    ]);
                    EmployeeLoanRepayment::create([
                        'payroll_session_id' => $postSession->id,
                        'employee_loan_id' => $loan->id,
                        'employee_id' => $loan->employee_id,
                        'repayment_number' => Numbers::next('LRP', $data['posting_date']),
                        'source' => 'PAYROLL',
                        'payroll_run_id' => $run->id,
                        'payroll_item_id' => $createdItem->id,
                        'repayment_date' => $data['posting_date'],
                        'amount_minor' => $entry['loan_deduction_minor'],
                        'payment_method' => 'salary_deduction',
                        'reference_number' => $run->run_number,
                        'status' => 'POSTED',
                        'notes' => "Deducted via payroll {$run->run_number}",
                        'created_by' => $userId,
                    ]);
                }
            }

            Event::dispatch(new PayrollPosted($run, $userId));

            return $run->fresh(['items.employee', 'items.employeeLoan', 'glTransaction.entries.account']);
        });
    }

    public function payRun(PayrollRun $run, string $paymentMethod, string $paymentDate, int $userId): PayrollRun
    {
        return $this->distributeRun($run, $paymentMethod, $paymentDate, $userId);
    }

    public function reverseRun(PayrollRun $run, string $reason, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = PayrollRun::query()->with('items')->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== 'POSTED') {
                throw ValidationException::withMessages(['status' => 'Only a POSTED (unpaid) payroll run can be reversed.']);
            }
            $hasDisbursements = $locked->payment_gl_transaction_id !== null
                || $locked->items->contains(fn ($i) => $i->payout_status === 'DISTRIBUTED' || $i->release_gl_transaction_id !== null);
            if ($hasDisbursements) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot reverse a payroll run that already has distributed bank/cash salary payouts.',
                ]);
            }

            foreach ($locked->items->sortBy('employee_loan_id') as $item) {
                if ($item->employee_loan_id && $item->loan_deduction_minor > 0) {
                    $loan = EmployeeLoan::query()->lockForUpdate()->findOrFail($item->employee_loan_id);
                    $loan->update([
                        'remaining_minor' => min($loan->principal_minor, $loan->remaining_minor + $item->loan_deduction_minor),
                        'total_repaid_minor' => max(0, $loan->total_repaid_minor - $item->loan_deduction_minor),
                        'status' => 'ACTIVE',
                    ]);
                }
            }

            EmployeeLoanRepayment::where('payroll_run_id', $locked->id)
                ->where('source', 'PAYROLL')
                ->update(['status' => 'REVERSED']);

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $reversalDate);
            }

            HrPayrollAdjustment::where('applied_payroll_run_id', $locked->id)
                ->update(['status' => 'APPROVED', 'applied_payroll_run_id' => null]);

            $locked->update(['status' => 'REVERSED', 'stage' => 'REVERSED']);

            return $locked->fresh(['items.employee', 'glTransaction.reversal']);
        });
    }

    private function rebuildItemBreakdown(
        array $existing,
        int $baseMinor,
        int $stipendMinor,
        int $allowancesMinor,
        int $fuelWelfareMinor,
        int $bonusArrearsMinor,
        int $overtimePayMinor,
        int $attDedMinor,
        int $taxMinor,
        int $eobiMinor,
        int $pfEmpMinor,
        int $loanDedMinor,
        int $otherDedMinor
    ): array {
        $earnings = [['label' => 'Basic Salary', 'amount_minor' => $baseMinor]];
        if ($stipendMinor > 0) {
            $earnings[] = ['label' => 'Stipend', 'amount_minor' => $stipendMinor];
        }
        if ($allowancesMinor > 0) {
            $earnings[] = ['label' => 'Allowances', 'amount_minor' => $allowancesMinor];
        }
        if ($fuelWelfareMinor > 0) {
            $earnings[] = ['label' => 'Fuel & Welfare Allowances', 'amount_minor' => $fuelWelfareMinor];
        }
        if ($bonusArrearsMinor > 0) {
            $earnings[] = ['label' => 'Bonus & Arrears', 'amount_minor' => $bonusArrearsMinor];
        }
        if ($overtimePayMinor > 0) {
            $earnings[] = ['label' => 'Approved Overtime', 'amount_minor' => $overtimePayMinor];
        }

        $deductions = [];
        if ($attDedMinor > 0) {
            $deductions[] = ['label' => 'Attendance / Unpaid Leave Deduction', 'amount_minor' => $attDedMinor];
        }
        if ($taxMinor > 0) {
            $deductions[] = ['label' => 'Income Tax (FBR Slabs)', 'amount_minor' => $taxMinor];
        }
        if ($eobiMinor > 0) {
            $deductions[] = ['label' => 'EOBI Contribution', 'amount_minor' => $eobiMinor];
        }
        if ($pfEmpMinor > 0) {
            $deductions[] = ['label' => 'Provident Fund', 'amount_minor' => $pfEmpMinor];
        }
        if ($loanDedMinor > 0) {
            $deductions[] = ['label' => 'Loan / Salary Advance Recovery', 'amount_minor' => $loanDedMinor];
        }
        if ($otherDedMinor > 0) {
            $deductions[] = ['label' => 'Other Deductions / Fines', 'amount_minor' => $otherDedMinor];
        }

        $existing['earnings'] = $earnings;
        $existing['deductions'] = $deductions;

        return $existing;
    }
}
