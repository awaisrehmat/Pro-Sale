<?php

namespace App\Domain\Hr\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Services\PayrollSessionService;
use App\Models\{
    Employee,
    EmployeeLoan,
    EmployeeLoanRepayment,
    HrConfiguration,
    HrEmployeeStatusLog,
    HrExitClearance,
    HrFinalSettlement,
    HrLeaveBalance,
    PayrollItem,
};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinalSettlementService
{
    public const EXIT_TYPES = ['RESIGNATION', 'TERMINATION', 'CONTRACT_END', 'RETIREMENT'];

    public const DEFAULT_CLEARANCE_DEPARTMENTS = [
        ['code' => 'HOD', 'title' => 'Department Head & Handover', 'hint' => 'Responsibilities, files, and active deliverables handed over'],
        ['code' => 'IT', 'title' => 'IT & Systems Security', 'hint' => 'Laptop/hardware returned and email/ERP/VPN credentials revoked'],
        ['code' => 'ADMIN', 'title' => 'Administration & Assets', 'hint' => 'Employee ID card, keys, fuel card, and company property returned'],
        ['code' => 'FINANCE', 'title' => 'Finance & Accounts', 'hint' => 'Imprest cash, expense claims, and outstanding advances reconciled'],
    ];

    public function __construct(
        private readonly AccountingPostingService $accounting,
        private readonly PayrollSessionService $sessions,
    ) {}

    /**
     * Live preview calculator for Final Settlement entitlements & recoveries before saving.
     */
    public function preview(Employee $employee, array $input = [], ?HrFinalSettlement $existing = null): array
    {
        $hrConfig = HrConfiguration::forActiveCompany();

        $exitType = strtoupper((string) ($input['exit_type'] ?? $existing?->exit_type ?? 'RESIGNATION'));
        if (! in_array($exitType, self::EXIT_TYPES, true)) {
            $exitType = 'RESIGNATION';
        }

        $lwd = ! empty($input['last_working_date'])
            ? Carbon::parse($input['last_working_date'])
            : ($existing?->last_working_date ? Carbon::parse($existing->last_working_date) : now());

        $noticeDate = ! empty($input['notice_date'])
            ? Carbon::parse($input['notice_date'])
            : ($existing?->notice_date ? Carbon::parse($existing->notice_date) : $lwd->copy()->subDays(30));

        $noticePeriodDays = array_key_exists('notice_period_days', $input)
            ? max(0, (int) $input['notice_period_days'])
            : ($existing?->notice_period_days ?? 30);

        $waiveShortfall = array_key_exists('waive_notice_shortfall', $input)
            ? (bool) $input['waive_notice_shortfall']
            : (bool) ($existing?->waive_notice_shortfall ?? false);

        $noticeServedDays = $noticeDate->lte($lwd)
            ? min($noticePeriodDays, (int) $noticeDate->diffInDays($lwd))
            : 0;
        $noticeShortfallDays = $exitType === 'RESIGNATION'
            ? max(0, $noticePeriodDays - $noticeServedDays)
            : 0;

        $joiningDate = $employee->joining_date ? Carbon::parse($employee->joining_date) : $lwd;
        $tenureDays = $joiningDate->lte($lwd) ? ((int) $joiningDate->diffInDays($lwd) + 1) : 0;

        $baseMinor = (int) ($employee->base_salary_minor ?? 0);
        $perDayMinor = (int) round($baseMinor / 30);

        // Default unpaid salary days: day-of-month of LWD unless already included in a non-reversed payroll run for that month
        if (array_key_exists('unpaid_salary_days', $input) && $input['unpaid_salary_days'] !== '' && $input['unpaid_salary_days'] !== null) {
            $unpaidSalaryDays = max(0.0, round((float) $input['unpaid_salary_days'], 2));
        } elseif ($existing) {
            $unpaidSalaryDays = (float) $existing->unpaid_salary_days;
        } else {
            $alreadyInPayroll = PayrollItem::where('employee_id', $employee->id)
                ->whereHas('payrollRun', fn ($q) => $q
                    ->where('period_year', (int) $lwd->year)
                    ->where('period_month', (int) $lwd->month)
                    ->where('status', '!=', 'REVERSED'))
                ->exists();
            $unpaidSalaryDays = $alreadyInPayroll ? 0.0 : (float) min(30, (int) $lwd->day);
        }
        $unpaidSalaryMinor = (int) round($unpaidSalaryDays * $perDayMinor);

        // Encashable leave days (from encashable leave types in LWD year)
        $availableEncashableDays = (float) HrLeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('year', (int) $lwd->year)
            ->whereHas('leaveType', fn ($q) => $q->where('encashable', true))
            ->get()
            ->sum(fn (HrLeaveBalance $b) => max(0.0, (float) $b->allocated_days + (float) $b->carry_forward_days - (float) $b->used_days));

        if (array_key_exists('encashable_leave_days', $input) && $input['encashable_leave_days'] !== '' && $input['encashable_leave_days'] !== null) {
            $encashableDays = max(0.0, round((float) $input['encashable_leave_days'], 2));
        } elseif ($existing) {
            $encashableDays = (float) $existing->encashable_leave_days;
        } else {
            $encashableDays = round($availableEncashableDays, 2);
        }
        $leaveEncashmentMinor = (int) round($encashableDays * $perDayMinor);

        // Tenure-based Gratuity (honoring hr_configurations.gratuity_start_days)
        $gratuityStartDays = max(1, (int) $hrConfig->gratuity_start_days);
        $gratuityEligible = $tenureDays >= $gratuityStartDays;
        $gratuityYears = $gratuityEligible ? round($tenureDays / 365.0, 2) : 0.0;
        $formulaGratuityMinor = $gratuityEligible ? (int) round(($tenureDays / 365.0) * $baseMinor) : 0;

        if (array_key_exists('gratuity', $input) && $input['gratuity'] !== '' && $input['gratuity'] !== null) {
            $gratuityMinor = Money::fromDecimal($input['gratuity'])->minor;
        } elseif (array_key_exists('gratuity_minor', $input) && $input['gratuity_minor'] !== null) {
            $gratuityMinor = max(0, (int) $input['gratuity_minor']);
        } elseif ($existing) {
            $gratuityMinor = (int) $existing->gratuity_minor;
        } else {
            $gratuityMinor = $formulaGratuityMinor;
        }

        $otherEarningsMinor = $this->resolveMinor($input, 'other_earnings', $existing?->other_earnings_minor ?? 0);
        $manualOtherDedMinor = $this->resolveMinor(
            $input,
            'other_deductions',
            (int) ($existing?->breakdown_json['manual_other_deductions_minor'] ?? $existing?->other_deductions_minor ?? 0)
        );
        $clearanceAssetDedMinor = $existing
            ? (int) $existing->clearances()->sum('asset_deduction_minor')
            : 0;
        $otherDeductionsMinor = $manualOtherDedMinor + $clearanceAssetDedMinor;

        $requestedTaxMinor = $this->resolveMinor($input, 'tax_deduction', $existing?->tax_deduction_minor ?? 0);

        $noticeShortfallDedMinor = $waiveShortfall ? 0 : (int) round($noticeShortfallDays * $perDayMinor);

        // Active loans & salary advances
        $activeLoans = EmployeeLoan::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'ACTIVE')
            ->where('remaining_minor', '>', 0)
            ->orderBy('id')
            ->get(['id', 'loan_number', 'loan_type', 'principal_minor', 'remaining_minor']);
        $activeLoansMinor = (int) $activeLoans->sum('remaining_minor');

        $totalEarningsMinor = $unpaidSalaryMinor + $leaveEncashmentMinor + $gratuityMinor + $otherEarningsMinor;
        $internalDedMinor = $noticeShortfallDedMinor + $otherDeductionsMinor;
        $netExpenseMinor = max(0, $totalEarningsMinor - $internalDedMinor);

        $taxDeductionMinor = min($requestedTaxMinor, $netExpenseMinor);
        $availableAfterTaxMinor = max(0, $netExpenseMinor - $taxDeductionMinor);

        $requestedLoanRecoveryMinor = array_key_exists('loan_recovery', $input) && $input['loan_recovery'] !== '' && $input['loan_recovery'] !== null
            ? min($activeLoansMinor, Money::fromDecimal($input['loan_recovery'])->minor)
            : $activeLoansMinor;

        $loanRecoveryMinor = min($activeLoansMinor, $requestedLoanRecoveryMinor, $availableAfterTaxMinor);
        $unrecoveredLoanMinor = max(0, $activeLoansMinor - $loanRecoveryMinor);

        $effectiveInternalDedMinor = min($totalEarningsMinor, $internalDedMinor);
        $totalDeductionsMinor = $effectiveInternalDedMinor + $taxDeductionMinor + $loanRecoveryMinor;
        $netPayableMinor = max(0, $availableAfterTaxMinor - $loanRecoveryMinor);

        return [
            'employee_id' => $employee->id,
            'exit_type' => $exitType,
            'notice_date' => $noticeDate->toDateString(),
            'last_working_date' => $lwd->toDateString(),
            'joining_date' => $employee->joining_date?->toDateString(),
            'tenure_days' => $tenureDays,
            'gratuity_policy_start_days' => $gratuityStartDays,
            'notice_period_days' => $noticePeriodDays,
            'notice_served_days' => $noticeServedDays,
            'notice_shortfall_days' => $noticeShortfallDays,
            'waive_notice_shortfall' => $waiveShortfall,
            'base_salary_snapshot_minor' => $baseMinor,
            'per_day_rate_minor' => $perDayMinor,
            'unpaid_salary_days' => $unpaidSalaryDays,
            'unpaid_salary_minor' => $unpaidSalaryMinor,
            'available_encashable_leave_days' => round($availableEncashableDays, 2),
            'encashable_leave_days' => $encashableDays,
            'leave_encashment_minor' => $leaveEncashmentMinor,
            'gratuity_eligible' => $gratuityEligible,
            'gratuity_years' => $gratuityYears,
            'formula_gratuity_minor' => $formulaGratuityMinor,
            'gratuity_minor' => $gratuityMinor,
            'other_earnings_minor' => $otherEarningsMinor,
            'total_earnings_minor' => $totalEarningsMinor,
            'active_loans' => $activeLoans,
            'active_loans_total_minor' => $activeLoansMinor,
            'loan_recovery_minor' => $loanRecoveryMinor,
            'unrecovered_loan_minor' => $unrecoveredLoanMinor,
            'notice_shortfall_deduction_minor' => $noticeShortfallDedMinor,
            'tax_deduction_minor' => $taxDeductionMinor,
            'manual_other_deductions_minor' => $manualOtherDedMinor,
            'clearance_asset_deductions_minor' => $clearanceAssetDedMinor,
            'other_deductions_minor' => $otherDeductionsMinor,
            'net_expense_minor' => $netExpenseMinor,
            'total_deductions_minor' => $totalDeductionsMinor,
            'net_payable_minor' => $netPayableMinor,
        ];
    }

    /**
     * Initiate or update an employee Final Settlement case and seed its 4-department Exit Clearance checklist.
     */
    public function saveSettlement(Employee $employee, array $input, ?int $userId = null, ?HrFinalSettlement $existing = null): HrFinalSettlement
    {
        return DB::transaction(function () use ($employee, $input, $userId, $existing): HrFinalSettlement {
            if ($existing) {
                if ($existing->status !== 'INITIATED') {
                    throw ValidationException::withMessages(['status' => 'Only INITIATED final settlements can be modified.']);
                }
            } else {
                $duplicate = HrFinalSettlement::where('employee_id', $employee->id)
                    ->whereIn('status', ['INITIATED', 'APPROVED', 'PAID'])
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'employee_id' => "An active or completed Final Settlement already exists for {$employee->name}.",
                    ]);
                }
            }

            $calc = $this->preview($employee, $input, $existing);
            $activeSession = $this->sessions->resolveOrActive(null, $userId);

            $attrs = [
                'payroll_session_id' => $existing?->payroll_session_id ?? $activeSession?->id,
                'employee_id' => $employee->id,
                'exit_type' => $calc['exit_type'],
                'notice_date' => $calc['notice_date'],
                'last_working_date' => $calc['last_working_date'],
                'notice_period_days' => $calc['notice_period_days'],
                'notice_served_days' => $calc['notice_served_days'],
                'notice_shortfall_days' => $calc['notice_shortfall_days'],
                'waive_notice_shortfall' => $calc['waive_notice_shortfall'],
                'tenure_days' => $calc['tenure_days'],
                'exit_reason' => $input['exit_reason'] ?? $existing?->exit_reason ?? null,
                'base_salary_snapshot_minor' => $calc['base_salary_snapshot_minor'],
                'per_day_rate_minor' => $calc['per_day_rate_minor'],
                'unpaid_salary_days' => $calc['unpaid_salary_days'],
                'unpaid_salary_minor' => $calc['unpaid_salary_minor'],
                'encashable_leave_days' => $calc['encashable_leave_days'],
                'leave_encashment_minor' => $calc['leave_encashment_minor'],
                'gratuity_eligible' => $calc['gratuity_eligible'],
                'gratuity_years' => $calc['gratuity_years'],
                'gratuity_minor' => $calc['gratuity_minor'],
                'other_earnings_minor' => $calc['other_earnings_minor'],
                'total_earnings_minor' => $calc['total_earnings_minor'],
                'loan_recovery_minor' => $calc['loan_recovery_minor'],
                'notice_shortfall_deduction_minor' => $calc['notice_shortfall_deduction_minor'],
                'tax_deduction_minor' => $calc['tax_deduction_minor'],
                'other_deductions_minor' => $calc['other_deductions_minor'],
                'total_deductions_minor' => $calc['total_deductions_minor'],
                'net_payable_minor' => $calc['net_payable_minor'],
                'notes' => $input['notes'] ?? $existing?->notes ?? null,
                'breakdown_json' => [
                    'net_expense_minor' => $calc['net_expense_minor'],
                    'manual_other_deductions_minor' => $calc['manual_other_deductions_minor'],
                    'clearance_asset_deductions_minor' => $calc['clearance_asset_deductions_minor'],
                    'active_loans_total_minor' => $calc['active_loans_total_minor'],
                    'unrecovered_loan_minor' => $calc['unrecovered_loan_minor'],
                    'formula_gratuity_minor' => $calc['formula_gratuity_minor'],
                    'gratuity_policy_start_days' => $calc['gratuity_policy_start_days'],
                ],
            ];

            if ($existing) {
                $existing->update($attrs);

                return $existing->fresh($this->defaultRelations());
            }

            $lwdYear = (int) Carbon::parse($calc['last_working_date'])->year;
            $attrs['company_id'] = $employee->company_id;
            $attrs['settlement_number'] = $this->nextSettlementNumber($employee->company_id, $lwdYear);
            $attrs['status'] = 'INITIATED';
            $attrs['initiated_by'] = $userId;

            $settlement = HrFinalSettlement::create($attrs);

            foreach (self::DEFAULT_CLEARANCE_DEPARTMENTS as $dept) {
                HrExitClearance::create([
                    'company_id' => $employee->company_id,
                    'final_settlement_id' => $settlement->id,
                    'department_code' => $dept['code'],
                    'title' => $dept['title'],
                    'checklist_hint' => $dept['hint'],
                    'status' => 'PENDING',
                    'asset_deduction_minor' => 0,
                ]);
            }

            return $settlement->fresh($this->defaultRelations());
        });
    }

    /**
     * Sign off (CLEARED / WAIVED / PENDING) on a department exit clearance gate and sync any asset recovery penalty.
     */
    public function updateClearance(HrExitClearance $clearance, array $data, ?int $userId = null): HrFinalSettlement
    {
        return DB::transaction(function () use ($clearance, $data, $userId): HrFinalSettlement {
            /** @var HrFinalSettlement $settlement */
            $settlement = HrFinalSettlement::query()->lockForUpdate()->findOrFail($clearance->final_settlement_id);
            if ($settlement->status !== 'INITIATED') {
                throw ValidationException::withMessages(['status' => 'Clearance checklist is locked once Final Settlement is approved.']);
            }

            $status = strtoupper((string) ($data['status'] ?? 'CLEARED'));
            if (! in_array($status, ['PENDING', 'CLEARED', 'WAIVED'], true)) {
                throw ValidationException::withMessages(['status' => 'Invalid clearance status.']);
            }

            $assetDedMinor = array_key_exists('asset_deduction', $data) && $data['asset_deduction'] !== '' && $data['asset_deduction'] !== null
                ? Money::fromDecimal($data['asset_deduction'])->minor
                : $clearance->asset_deduction_minor;

            $clearance->update([
                'status' => $status,
                'asset_deduction_minor' => $status === 'WAIVED' ? 0 : $assetDedMinor,
                'remarks' => $data['remarks'] ?? $clearance->remarks,
                'cleared_by' => $status === 'PENDING' ? null : $userId,
                'cleared_at' => $status === 'PENDING' ? null : now(),
            ]);

            // Recalculate settlement totals automatically to incorporate updated clearance asset deductions
            $employee = Employee::findOrFail($settlement->employee_id);

            return $this->saveSettlement($employee, [], $userId, $settlement->fresh());
        });
    }

    /**
     * Convenience helper to clear all pending department gates in one action (HR Admin / Executive sign-off).
     */
    public function clearAllDepartments(HrFinalSettlement $settlement, ?string $remarks, ?int $userId = null): HrFinalSettlement
    {
        return DB::transaction(function () use ($settlement, $remarks, $userId): HrFinalSettlement {
            $locked = HrFinalSettlement::query()->with('clearances')->lockForUpdate()->findOrFail($settlement->id);
            if ($locked->status !== 'INITIATED') {
                throw ValidationException::withMessages(['status' => 'Only INITIATED settlements can update clearances.']);
            }

            foreach ($locked->clearances as $clr) {
                if ($clr->status === 'PENDING') {
                    $clr->update([
                        'status' => 'CLEARED',
                        'remarks' => $remarks ?: 'Cleared via consolidated HR & Finance sign-off',
                        'cleared_by' => $userId,
                        'cleared_at' => now(),
                    ]);
                }
            }

            return $locked->fresh($this->defaultRelations());
        });
    }

    /**
     * Finance Approve Final Settlement:
     * 1. Enforces all 4 department clearances are CLEARED or WAIVED.
     * 2. Recovers active Employee Loans / Salary Advances under row lock & logs EmployeeLoanRepayment rows.
     * 3. Posts balanced Double-Entry Accrual GL Journal (DR Salaries Expense / CR Tax + Loans Receivable + Net Salary Payable).
     * 4. Settles encashed leave balances & transitions Employee to RESIGNED / TERMINATED with status audit log.
     */
    public function approveSettlement(HrFinalSettlement $settlement, int $userId): HrFinalSettlement
    {
        return DB::transaction(function () use ($settlement, $userId): HrFinalSettlement {
            app(FinancialYearService::class)->lockActive();
            /** @var HrFinalSettlement $locked */
            $locked = HrFinalSettlement::query()->with(['clearances', 'employee'])->lockForUpdate()->findOrFail($settlement->id);

            if ($locked->status !== 'INITIATED') {
                throw ValidationException::withMessages(['status' => 'Only an INITIATED Final Settlement can be approved.']);
            }

            $pendingDepts = $locked->clearances->where('status', 'PENDING')->pluck('department_code')->all();
            if (! empty($pendingDepts)) {
                throw ValidationException::withMessages([
                    'clearances' => 'All exit clearance departments must be CLEARED or WAIVED before Finance Approval. Pending: '.implode(', ', $pendingDepts).'.',
                ]);
            }

            /** @var Employee $employee */
            $employee = Employee::query()->lockForUpdate()->findOrFail($locked->employee_id);
            $postingDate = $locked->last_working_date->toDateString();

            // Re-lock active loans and recover up to $locked->loan_recovery_minor in FIFO order
            $activeLoans = EmployeeLoan::query()
                ->where('employee_id', $employee->id)
                ->where('status', 'ACTIVE')
                ->where('remaining_minor', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $internalDedMinor = min(
                $locked->total_earnings_minor,
                $locked->notice_shortfall_deduction_minor + $locked->other_deductions_minor
            );
            $netExpenseMinor = max(0, $locked->total_earnings_minor - $internalDedMinor);
            $taxMinor = min($locked->tax_deduction_minor, $netExpenseMinor);
            $availableAfterTaxMinor = max(0, $netExpenseMinor - $taxMinor);

            $remainingToRecover = min($locked->loan_recovery_minor, (int) $activeLoans->sum('remaining_minor'), $availableAfterTaxMinor);
            $actualLoanRecovered = 0;
            $repaymentRows = [];

            foreach ($activeLoans as $loan) {
                if ($remainingToRecover <= 0) {
                    break;
                }
                $take = min($loan->remaining_minor, $remainingToRecover);
                if ($take <= 0) {
                    continue;
                }
                $newRemaining = $loan->remaining_minor - $take;
                $loan->update([
                    'remaining_minor' => $newRemaining,
                    'total_repaid_minor' => $loan->total_repaid_minor + $take,
                    'status' => $newRemaining === 0 ? 'SETTLED' : 'ACTIVE',
                ]);

                $repaymentRows[] = EmployeeLoanRepayment::create([
                    'payroll_session_id' => $locked->payroll_session_id,
                    'employee_loan_id' => $loan->id,
                    'employee_id' => $employee->id,
                    'repayment_number' => Numbers::next('LRP', $postingDate),
                    'source' => 'SETTLEMENT',
                    'repayment_date' => $postingDate,
                    'amount_minor' => $take,
                    'payment_method' => 'salary_deduction',
                    'reference_number' => $locked->settlement_number,
                    'status' => 'POSTED',
                    'notes' => "Recovered via Final Settlement {$locked->settlement_number}",
                    'created_by' => $userId,
                ]);

                $actualLoanRecovered += $take;
                $remainingToRecover -= $take;
            }

            $netPayableMinor = max(0, $availableAfterTaxMinor - $actualLoanRecovered);
            $totalDeductionsMinor = $internalDedMinor + $taxMinor + $actualLoanRecovered;

            $glTxId = null;
            if ($netExpenseMinor > 0) {
                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'FINAL_SETTLEMENT_APPROVED',
                    postingDate: $postingDate,
                    idempotencyKey: "hr_final_settlement:{$locked->id}:approve:v1",
                    createdBy: $userId,
                )
                    ->channel(PostingChannel::SYSTEM)
                    ->source('hr_final_settlement', $locked->id)
                    ->description("Final settlement accrual {$locked->settlement_number} for {$employee->name} ({$employee->employee_code})")
                    ->auditSnapshot([
                        'settlement_number' => $locked->settlement_number,
                        'employee_id' => $employee->id,
                        'exit_type' => $locked->exit_type,
                        'total_earnings_minor' => $locked->total_earnings_minor,
                        'net_expense_minor' => $netExpenseMinor,
                        'tax_deduction_minor' => $taxMinor,
                        'loan_recovery_minor' => $actualLoanRecovered,
                        'net_payable_minor' => $netPayableMinor,
                    ])
                    ->debit(
                        SystemAccountTag::SALARIES_EXPENSE,
                        $netExpenseMinor,
                        null,
                        null,
                        "Final settlement expense ({$locked->settlement_number})"
                    );

                if ($taxMinor > 0) {
                    $builder->credit(
                        SystemAccountTag::TAX_PAYABLE,
                        $taxMinor,
                        null,
                        null,
                        "Final settlement withholding tax ({$locked->settlement_number})"
                    );
                }
                if ($actualLoanRecovered > 0) {
                    $builder->credit(
                        SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE,
                        $actualLoanRecovered,
                        SubledgerType::EMPLOYEE,
                        $employee->id,
                        "Loan/advance recovery on final settlement ({$locked->settlement_number})"
                    );
                }
                if ($netPayableMinor > 0) {
                    $builder->credit(
                        SystemAccountTag::NET_SALARY_PAYABLE,
                        $netPayableMinor,
                        SubledgerType::EMPLOYEE,
                        $employee->id,
                        "Final settlement net payable ({$locked->settlement_number})"
                    );
                }

                $tx = $this->accounting->post($builder);
                $glTxId = $tx->id;

                if (! empty($repaymentRows)) {
                    EmployeeLoanRepayment::whereIn('id', array_map(fn ($r) => $r->id, $repaymentRows))
                        ->update(['gl_transaction_id' => $glTxId]);
                }
            }

            // Deduct encashed leave days from encashable leave balances
            if ($locked->encashable_leave_days > 0) {
                $remainingDaysToConsume = (float) $locked->encashable_leave_days;
                $balances = HrLeaveBalance::query()
                    ->where('employee_id', $employee->id)
                    ->where('year', (int) $locked->last_working_date->year)
                    ->whereHas('leaveType', fn ($q) => $q->where('encashable', true))
                    ->lockForUpdate()
                    ->get();

                foreach ($balances as $bal) {
                    if ($remainingDaysToConsume <= 0) {
                        break;
                    }
                    $avail = max(0.0, (float) $bal->allocated_days + (float) $bal->carry_forward_days - (float) $bal->used_days);
                    $use = min($avail, $remainingDaysToConsume);
                    if ($use > 0) {
                        $newUsed = round((float) $bal->used_days + $use, 2);
                        $newRem = max(0.0, round((float) $bal->allocated_days + (float) $bal->carry_forward_days - $newUsed - (float) $bal->pending_days, 2));
                        $bal->update(['used_days' => $newUsed, 'remaining_days' => $newRem]);
                        $remainingDaysToConsume -= $use;
                    }
                }
            }

            // Transition employee to exited status if still active
            $targetEmpStatus = $locked->exit_type === 'TERMINATION' ? 'TERMINATED' : 'RESIGNED';
            $oldStatus = $employee->status;
            if (! in_array($oldStatus, ['RESIGNED', 'TERMINATED'], true) || ! $employee->exit_date) {
                $employee->update([
                    'status' => $targetEmpStatus,
                    'status_changed_at' => $postingDate,
                    'exit_date' => $postingDate,
                    'is_active' => false,
                ]);
                if ($oldStatus !== $targetEmpStatus) {
                    HrEmployeeStatusLog::create([
                        'employee_id' => $employee->id,
                        'from_status' => $oldStatus,
                        'to_status' => $targetEmpStatus,
                        'effective_date' => $postingDate,
                        'reason' => "Final settlement {$locked->settlement_number} approved ({$locked->exit_type})",
                        'changed_by' => $userId,
                    ]);
                }
            }

            $isZeroNet = $netPayableMinor === 0;
            $locked->update([
                'tax_deduction_minor' => $taxMinor,
                'loan_recovery_minor' => $actualLoanRecovered,
                'total_deductions_minor' => $totalDeductionsMinor,
                'net_payable_minor' => $netPayableMinor,
                'gl_transaction_id' => $glTxId,
                'status' => $isZeroNet ? 'PAID' : 'APPROVED',
                'approved_by' => $userId,
                'approved_at' => now(),
                'paid_by' => $isZeroNet ? $userId : null,
                'paid_at' => $isZeroNet ? now() : null,
                'payment_date' => $isZeroNet ? $postingDate : null,
            ]);

            return $locked->fresh($this->defaultRelations());
        });
    }

    /**
     * Disburse Final Settlement via Split Bank + Cash Payout:
     * DR Net Salary Payable (EMPLOYEE) / CR Main Operating Bank + CR Cash on Hand.
     */
    public function disburseSettlement(HrFinalSettlement $settlement, array $data, int $userId): HrFinalSettlement
    {
        return DB::transaction(function () use ($settlement, $data, $userId): HrFinalSettlement {
            app(FinancialYearService::class)->lockActive();
            /** @var HrFinalSettlement $locked */
            $locked = HrFinalSettlement::query()->with('employee')->lockForUpdate()->findOrFail($settlement->id);

            if ($locked->status !== 'APPROVED') {
                throw ValidationException::withMessages(['status' => 'Only a Finance-APPROVED settlement awaiting payout can be disbursed.']);
            }

            $paidBankMinor = array_key_exists('paid_bank', $data) && $data['paid_bank'] !== '' && $data['paid_bank'] !== null
                ? Money::fromDecimal($data['paid_bank'])->minor
                : 0;
            $paidCashMinor = array_key_exists('paid_cash', $data) && $data['paid_cash'] !== '' && $data['paid_cash'] !== null
                ? Money::fromDecimal($data['paid_cash'])->minor
                : 0;

            if (($paidBankMinor + $paidCashMinor) !== $locked->net_payable_minor) {
                throw ValidationException::withMessages([
                    'paid_bank' => sprintf(
                        'Bank (PKR %s) + Cash (PKR %s) must equal exact Net Payable (PKR %s).',
                        number_format($paidBankMinor / 100, 2),
                        number_format($paidCashMinor / 100, 2),
                        number_format($locked->net_payable_minor / 100, 2),
                    ),
                ]);
            }

            $paymentDate = Carbon::parse($data['payment_date'] ?? now()->toDateString())->toDateString();
            $payGlId = null;

            if ($locked->net_payable_minor > 0) {
                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'FINAL_SETTLEMENT_PAID',
                    postingDate: $paymentDate,
                    idempotencyKey: "hr_final_settlement:{$locked->id}:pay:v1",
                    createdBy: $userId,
                )
                    ->channel(PostingChannel::SYSTEM)
                    ->source('hr_final_settlement_payment', $locked->id)
                    ->description("Final settlement payout {$locked->settlement_number} to {$locked->employee->name}")
                    ->auditSnapshot([
                        'settlement_number' => $locked->settlement_number,
                        'employee_id' => $locked->employee_id,
                        'net_payable_minor' => $locked->net_payable_minor,
                        'paid_bank_minor' => $paidBankMinor,
                        'paid_cash_minor' => $paidCashMinor,
                        'payment_reference' => $data['payment_reference'] ?? null,
                    ])
                    ->debit(
                        SystemAccountTag::NET_SALARY_PAYABLE,
                        $locked->net_payable_minor,
                        SubledgerType::EMPLOYEE,
                        $locked->employee_id,
                        "Final settlement liability cleared ({$locked->settlement_number})"
                    );

                if ($paidBankMinor > 0) {
                    $builder->credit(
                        SystemAccountTag::BANK_MAIN,
                        $paidBankMinor,
                        null,
                        null,
                        "Final settlement bank transfer ({$locked->settlement_number})"
                    );
                }
                if ($paidCashMinor > 0) {
                    $builder->credit(
                        SystemAccountTag::CASH_MAIN,
                        $paidCashMinor,
                        null,
                        null,
                        "Final settlement cash payout ({$locked->settlement_number})"
                    );
                }

                $tx = $this->accounting->post($builder);
                $payGlId = $tx->id;
            }

            $locked->update([
                'paid_bank_minor' => $paidBankMinor,
                'paid_cash_minor' => $paidCashMinor,
                'payment_date' => $paymentDate,
                'payment_reference' => $data['payment_reference'] ?? ('FNS-PAY-'.$locked->settlement_number),
                'payment_gl_transaction_id' => $payGlId,
                'status' => 'PAID',
                'paid_by' => $userId,
                'paid_at' => now(),
            ]);

            return $locked->fresh($this->defaultRelations());
        });
    }

    public function cancelSettlement(HrFinalSettlement $settlement): HrFinalSettlement
    {
        if ($settlement->status !== 'INITIATED') {
            throw ValidationException::withMessages(['status' => 'Only INITIATED (unposted) settlements can be cancelled.']);
        }
        $settlement->update(['status' => 'CANCELLED']);

        return $settlement->fresh($this->defaultRelations());
    }

    public function defaultRelations(): array
    {
        return [
            'employee:id,employee_code,name,cnic,department_id,designation_id,designation,location_id,joining_date,exit_date,status,base_salary_minor,payment_mode,bank_name,bank_account_number,iban',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'employee.location:id,code,name',
            'clearances.clearer:id,name',
            'glTransaction.entries.account',
            'paymentGlTransaction.entries.account',
            'initiator:id,name',
            'approver:id,name',
            'payer:id,name',
        ];
    }

    protected function resolveMinor(array $input, string $decimalKey, int $fallbackMinor): int
    {
        if (array_key_exists($decimalKey, $input) && $input[$decimalKey] !== '' && $input[$decimalKey] !== null) {
            return max(0, Money::fromDecimal($input[$decimalKey])->minor);
        }
        $minorKey = $decimalKey.'_minor';
        if (array_key_exists($minorKey, $input) && $input[$minorKey] !== null) {
            return max(0, (int) $input[$minorKey]);
        }

        return max(0, $fallbackMinor);
    }

    protected function nextSettlementNumber(int $companyId, int $year): string
    {
        $head = "FNS-{$year}-";
        $latest = HrFinalSettlement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('settlement_number', 'like', "{$head}%")
            ->orderByDesc('id')
            ->value('settlement_number');
        $existingMax = ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) ? (int) $m[1] : 0;

        return \App\Support\Numbers::nextSequential('FNS', (string) $year, $head, 4, $existingMax, $companyId);
    }
}
