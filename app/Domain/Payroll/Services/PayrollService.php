<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\Events\{PayrollPaid, PayrollPosted};
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, EmployeeLoan, PayrollRun};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Validation\ValidationException;

class PayrollService
{
    public function __construct(
        private readonly AccountingPostingService $accounting,
    ) {}

    /**
     * Post a monthly payroll run with automatic employee loan installment deductions.
     * GL: DR Salaries Expense / CR Employee Loans Receivable (EMPLOYEE) + CR Net Salary Payable (EMPLOYEE).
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

            $run = PayrollRun::create([
                'run_number' => Numbers::next('PAY', $data['posting_date']),
                'period_year' => (int) $data['period_year'],
                'period_month' => (int) $data['period_month'],
                'posting_date' => $data['posting_date'],
                'status' => 'POSTED',
                'total_gross_minor' => $totalGross,
                'total_loan_deduction_minor' => $totalDeduction,
                'total_net_payable_minor' => $totalNet,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $entry) {
                /** @var EmployeeLoan|null $loan */
                $loan = $entry['loan'];
                $run->items()->create([
                    'employee_id' => $entry['employee_id'],
                    'employee_loan_id' => $loan?->id,
                    'gross_salary_minor' => $entry['gross_salary_minor'],
                    'loan_deduction_minor' => $entry['loan_deduction_minor'],
                    'net_salary_minor' => $entry['net_salary_minor'],
                ]);

                if ($loan && $entry['loan_deduction_minor'] > 0) {
                    $remaining = max(0, $loan->remaining_minor - $entry['loan_deduction_minor']);
                    $loan->update([
                        'remaining_minor' => $remaining,
                        'status' => $remaining === 0 ? 'SETTLED' : 'ACTIVE',
                    ]);
                }
            }

            Event::dispatch(new PayrollPosted($run, $userId));

            return $run->fresh(['items.employee', 'items.employeeLoan', 'glTransaction.entries.account']);
        });
    }

    public function payRun(PayrollRun $run, string $paymentMethod, string $paymentDate, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $paymentMethod, $paymentDate, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = PayrollRun::query()->with('items')->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== 'POSTED') {
                throw ValidationException::withMessages(['status' => 'Only a POSTED payroll run can be disbursed.']);
            }

            Event::dispatch(new PayrollPaid($locked, $paymentMethod, $paymentDate, $userId));
            $locked->update(['status' => 'PAID']);

            return $locked->fresh(['items.employee', 'glTransaction', 'paymentGlTransaction.entries.account']);
        });
    }

    public function reverseRun(PayrollRun $run, string $reason, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($run, $reason, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = PayrollRun::query()->with('items')->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== 'POSTED') {
                throw ValidationException::withMessages(['status' => 'Only a POSTED (unpaid) payroll run can be reversed.']);
            }

            foreach ($locked->items->sortBy('employee_loan_id') as $item) {
                if ($item->employee_loan_id && $item->loan_deduction_minor > 0) {
                    $loan = EmployeeLoan::query()->lockForUpdate()->findOrFail($item->employee_loan_id);
                    $loan->update([
                        'remaining_minor' => $loan->remaining_minor + $item->loan_deduction_minor,
                        'status' => 'ACTIVE',
                    ]);
                }
            }

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId);
            }

            $locked->update(['status' => 'REVERSED']);

            return $locked->fresh(['items.employee', 'glTransaction.reversal']);
        });
    }
}
