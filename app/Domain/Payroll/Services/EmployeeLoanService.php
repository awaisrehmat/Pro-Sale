<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Events\EmployeeLoanDisbursed;
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, EmployeeLoan, EmployeeLoanRepayment, HrConfiguration};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Validation\ValidationException;

class EmployeeLoanService
{
    public const LOAN_TYPES = ['LOAN', 'SALARY_ADVANCE'];

    public const REPAYMENT_MODES = ['SALARY', 'MANUAL', 'BOTH'];

    public function __construct(
        private readonly AccountingPostingService $accounting,
        private readonly PayrollSessionService $sessions,
    ) {}

    /**
     * Disburse an employee loan or salary advance:
     * DR Employee Loans & Advances Receivable (EMPLOYEE sub-ledger) / CR Bank or Cash.
     */
    public function disburse(array $data, int $userId): EmployeeLoan
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $employee = Employee::where('is_active', true)->findOrFail($data['employee_id']);

            $loanType = strtoupper((string) ($data['loan_type'] ?? 'LOAN'));
            if (! in_array($loanType, self::LOAN_TYPES, true)) {
                throw ValidationException::withMessages(['loan_type' => 'Invalid facility type. Choose LOAN or SALARY_ADVANCE.']);
            }

            $repaymentMode = strtoupper((string) ($data['repayment_mode'] ?? 'SALARY'));
            if (! in_array($repaymentMode, self::REPAYMENT_MODES, true)) {
                throw ValidationException::withMessages(['repayment_mode' => 'Invalid repayment mode. Choose SALARY, MANUAL, or BOTH.']);
            }

            $principalMinor = isset($data['principal_minor'])
                ? (int) $data['principal_minor']
                : Money::fromDecimal($data['principal'])->minor;

            if ($principalMinor <= 0) {
                throw ValidationException::withMessages(['principal' => 'Amount must be greater than zero.']);
            }

            // For Salary Advance or Manual-only loans, installment defaults to full principal if omitted
            if (isset($data['installment_minor'])) {
                $installmentMinor = (int) $data['installment_minor'];
            } elseif (isset($data['installment']) && $data['installment'] !== '' && $data['installment'] !== null) {
                $installmentMinor = Money::fromDecimal($data['installment'])->minor;
            } else {
                $installmentMinor = $principalMinor;
            }

            if ($installmentMinor <= 0 || $installmentMinor > $principalMinor) {
                throw ValidationException::withMessages(['installment' => 'Installment must be positive and cannot exceed principal.']);
            }

            // Enforce organization-wide HR Loan Policies (hr_configurations)
            $hrConfig = HrConfiguration::forActiveCompany();
            if ($loanType === 'LOAN' && $hrConfig->max_loan_salary_multiplier > 0 && $employee->base_salary_minor > 0) {
                $maxAllowedMinor = (int) round($employee->base_salary_minor * $hrConfig->max_loan_salary_multiplier);
                if ($principalMinor > $maxAllowedMinor) {
                    throw ValidationException::withMessages([
                        'principal' => 'Loan amount exceeds organization policy ceiling (max '
                            .$hrConfig->max_loan_salary_multiplier
                            .'x monthly base salary = PKR '
                            .number_format($maxAllowedMinor / 100, 2).').',
                    ]);
                }
            }
            if ($loanType === 'LOAN' && $repaymentMode !== 'MANUAL' && $hrConfig->max_loan_installments > 0) {
                $monthsNeeded = (int) ceil($principalMinor / $installmentMinor);
                if ($monthsNeeded > $hrConfig->max_loan_installments) {
                    throw ValidationException::withMessages([
                        'installment' => "Repayment schedule ({$monthsNeeded} months) exceeds maximum allowed installments ({$hrConfig->max_loan_installments} months).",
                    ]);
                }
            }

            $disbursedCarbon = Carbon::parse($data['disbursed_date']);
            $explicitSessionId = ! empty($data['payroll_session_id']) ? (int) $data['payroll_session_id'] : null;
            $session = $this->sessions->resolve($explicitSessionId, (int) $disbursedCarbon->year, (int) $disbursedCarbon->month, $userId);
            if ($explicitSessionId) {
                $this->sessions->assertWritable($session, 'disburse loans or salary advances');
            }

            $targetYear = ! empty($data['target_period_year'])
                ? (int) $data['target_period_year']
                : ($loanType === 'SALARY_ADVANCE' ? (int) $session->period_year : null);
            $targetMonth = ! empty($data['target_period_month'])
                ? (int) $data['target_period_month']
                : ($loanType === 'SALARY_ADVANCE' ? (int) $session->period_month : null);

            $prefix = $loanType === 'SALARY_ADVANCE' ? 'ADV' : 'ELN';

            $loan = EmployeeLoan::create([
                'payroll_session_id' => $session->id,
                'loan_number' => Numbers::next($prefix, $data['disbursed_date']),
                'employee_id' => $employee->id,
                'loan_type' => $loanType,
                'repayment_mode' => $repaymentMode,
                'target_period_year' => $targetYear,
                'target_period_month' => $targetMonth,
                'disbursed_date' => $data['disbursed_date'],
                'principal_minor' => $principalMinor,
                'installment_minor' => $installmentMinor,
                'remaining_minor' => $principalMinor,
                'total_repaid_minor' => 0,
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'status' => 'ACTIVE',
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            Event::dispatch(new EmployeeLoanDisbursed($loan, $userId));

            return $loan->fresh(['employee.department', 'glTransaction.entries.account', 'repayments']);
        });
    }

    /**
     * Record a manual cash/bank repayment against an active loan or salary advance.
     * Posts balanced GL entry: DR Cash/Bank (1xxx) / CR Employee Loans Receivable (1xxx + EMPLOYEE).
     */
    public function recordManualRepayment(EmployeeLoan $loan, array $data, int $userId): EmployeeLoanRepayment
    {
        return DB::transaction(function () use ($loan, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            /** @var EmployeeLoan $locked */
            $locked = EmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);

            if ($locked->status !== 'ACTIVE' || $locked->remaining_minor <= 0) {
                throw ValidationException::withMessages(['status' => 'Only ACTIVE loans or advances with a remaining balance can accept repayments.']);
            }

            $amountMinor = isset($data['amount_minor'])
                ? (int) $data['amount_minor']
                : Money::fromDecimal($data['amount'])->minor;

            if ($amountMinor <= 0) {
                throw ValidationException::withMessages(['amount' => 'Repayment amount must be greater than zero.']);
            }
            if ($amountMinor > $locked->remaining_minor) {
                throw ValidationException::withMessages([
                    'amount' => 'Repayment amount exceeds remaining balance (PKR '.number_format($locked->remaining_minor / 100, 2).').',
                ]);
            }

            $repaymentDate = Carbon::parse($data['repayment_date'])->toDateString();
            $repCarbon = Carbon::parse($repaymentDate);
            $explicitRepSessionId = ! empty($data['payroll_session_id']) ? (int) $data['payroll_session_id'] : null;
            $repSession = $this->sessions->resolve($explicitRepSessionId, (int) $repCarbon->year, (int) $repCarbon->month, $userId);
            if ($explicitRepSessionId) {
                $this->sessions->assertWritable($repSession, 'record manual repayments');
            }

            $paymentMethod = (string) ($data['payment_method'] ?? 'cash');

            $repayment = EmployeeLoanRepayment::create([
                'payroll_session_id' => $repSession->id,
                'employee_loan_id' => $locked->id,
                'employee_id' => $locked->employee_id,
                'repayment_number' => Numbers::next('LRP', $repaymentDate),
                'source' => 'MANUAL',
                'repayment_date' => $repaymentDate,
                'amount_minor' => $amountMinor,
                'payment_method' => $paymentMethod,
                'reference_number' => $data['reference_number'] ?? null,
                'status' => 'POSTED',
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            $cashTag = SystemAccountTag::forPaymentMethod($paymentMethod);
            $label = $locked->loan_type === 'SALARY_ADVANCE' ? 'Salary advance' : 'Employee loan';

            $builder = JournalEntryBuilder::forEvent(
                eventType: 'EMPLOYEE_LOAN_MANUAL_REPAYMENT',
                postingDate: $repaymentDate,
                idempotencyKey: "employee_loan_repayment:{$repayment->id}:v1",
                createdBy: $userId,
            )
                ->channel(PostingChannel::SYSTEM)
                ->source('employee_loan_repayment', $repayment->id)
                ->description("{$label} manual repayment {$repayment->repayment_number} for {$locked->loan_number}")
                ->auditSnapshot([
                    'repayment_number' => $repayment->repayment_number,
                    'loan_number' => $locked->loan_number,
                    'loan_type' => $locked->loan_type,
                    'employee_id' => $locked->employee_id,
                    'amount_minor' => $amountMinor,
                    'payment_method' => $paymentMethod,
                    'reference_number' => $repayment->reference_number,
                ])
                ->debit(
                    $cashTag,
                    $amountMinor,
                    null,
                    null,
                    "Manual repayment received for {$locked->loan_number} ({$paymentMethod})",
                )
                ->credit(
                    SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE,
                    $amountMinor,
                    SubledgerType::EMPLOYEE,
                    $locked->employee_id,
                    "Manual repayment reducing {$locked->loan_number}",
                );

            $tx = $this->accounting->post($builder);
            $repayment->update(['gl_transaction_id' => $tx->id]);

            $newRemaining = max(0, $locked->remaining_minor - $amountMinor);
            $locked->update([
                'remaining_minor' => $newRemaining,
                'total_repaid_minor' => $locked->total_repaid_minor + $amountMinor,
                'status' => $newRemaining === 0 ? 'SETTLED' : 'ACTIVE',
            ]);

            return $repayment->fresh(['loan', 'employee', 'glTransaction.entries.account', 'creator']);
        });
    }

    /**
     * Reverse a manual loan/advance repayment and mirror its GL transaction.
     */
    public function reverseRepayment(EmployeeLoanRepayment $repayment, string $reason, int $userId): EmployeeLoanRepayment
    {
        return DB::transaction(function () use ($repayment, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            /** @var EmployeeLoanRepayment $lockedRep */
            $lockedRep = EmployeeLoanRepayment::query()->lockForUpdate()->findOrFail($repayment->id);

            if ($lockedRep->source !== 'MANUAL') {
                throw ValidationException::withMessages(['source' => 'Payroll deductions can only be reversed by reversing their payroll run.']);
            }
            if ($lockedRep->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Repayment is already reversed.']);
            }

            /** @var EmployeeLoan $lockedLoan */
            $lockedLoan = EmployeeLoan::query()->lockForUpdate()->findOrFail($lockedRep->employee_loan_id);

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            if ($lockedRep->gl_transaction_id) {
                $this->accounting->reverseTransaction($lockedRep->gl_transaction_id, $reason, $userId, $reversalDate);
            }

            $lockedRep->update([
                'status' => 'REVERSED',
                'notes' => trim(($lockedRep->notes ? $lockedRep->notes.' | ' : '').'Reversed: '.$reason),
            ]);

            $lockedLoan->update([
                'remaining_minor' => min($lockedLoan->principal_minor, $lockedLoan->remaining_minor + $lockedRep->amount_minor),
                'total_repaid_minor' => max(0, $lockedLoan->total_repaid_minor - $lockedRep->amount_minor),
                'status' => 'ACTIVE',
            ]);

            return $lockedRep->fresh(['loan', 'employee', 'glTransaction.reversal']);
        });
    }

    public function reverse(EmployeeLoan $loan, string $reason, int $userId): EmployeeLoan
    {
        return DB::transaction(function () use ($loan, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = EmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);

            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Employee loan is already reversed.']);
            }
            if ($locked->remaining_minor < $locked->principal_minor) {
                throw ValidationException::withMessages(['status' => 'Cannot reverse a loan/advance after repayments or payroll deductions have already been posted.']);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $reversalDate);
            }

            $locked->update(['status' => 'REVERSED', 'remaining_minor' => 0]);

            return $locked->fresh(['employee', 'glTransaction.reversal']);
        });
    }
}
