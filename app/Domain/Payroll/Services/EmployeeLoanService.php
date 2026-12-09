<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Events\EmployeeLoanDisbursed;
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, EmployeeLoan};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Validation\ValidationException;

class EmployeeLoanService
{
    public function __construct(
        private readonly AccountingPostingService $accounting,
    ) {}

    /**
     * Disburse an employee advance/loan: DR Employee Loans Receivable / CR Bank or Cash.
     */
    public function disburse(array $data, int $userId): EmployeeLoan
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $employee = Employee::where('is_active', true)->findOrFail($data['employee_id']);

            $principalMinor = isset($data['principal_minor'])
                ? (int) $data['principal_minor']
                : Money::fromDecimal($data['principal'])->minor;
            $installmentMinor = isset($data['installment_minor'])
                ? (int) $data['installment_minor']
                : Money::fromDecimal($data['installment'])->minor;

            if ($principalMinor <= 0) {
                throw ValidationException::withMessages(['principal' => 'Loan principal must be greater than zero.']);
            }
            if ($installmentMinor <= 0 || $installmentMinor > $principalMinor) {
                throw ValidationException::withMessages(['installment' => 'Installment must be positive and cannot exceed principal.']);
            }

            $loan = EmployeeLoan::create([
                'loan_number' => Numbers::next('ELN', $data['disbursed_date']),
                'employee_id' => $employee->id,
                'disbursed_date' => $data['disbursed_date'],
                'principal_minor' => $principalMinor,
                'installment_minor' => $installmentMinor,
                'remaining_minor' => $principalMinor,
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'status' => 'ACTIVE',
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            Event::dispatch(new EmployeeLoanDisbursed($loan, $userId));

            return $loan->fresh(['employee', 'glTransaction.entries.account']);
        });
    }

    public function reverse(EmployeeLoan $loan, string $reason, int $userId): EmployeeLoan
    {
        return DB::transaction(function () use ($loan, $reason, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = EmployeeLoan::query()->lockForUpdate()->findOrFail($loan->id);

            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Employee loan is already reversed.']);
            }
            if ($locked->remaining_minor < $locked->principal_minor) {
                throw ValidationException::withMessages(['status' => 'Cannot reverse a loan after payroll deductions have already been posted.']);
            }

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId);
            }

            $locked->update(['status' => 'REVERSED', 'remaining_minor' => 0]);

            return $locked->fresh(['employee', 'glTransaction.reversal']);
        });
    }
}
