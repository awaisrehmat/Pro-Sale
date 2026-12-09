<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\{SubledgerType, SystemAccountTag};
use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService};
use App\Models\{ChartOfAccount, Company, Employee, FinancialYear, Group, LedgerEntry, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollLoansGlTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Employee $employee;

    private EmployeeLoanService $loanService;

    private PayrollService $payrollService;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'HR Group', 'code' => 'HRG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'HR Co', 'code' => 'HRCO']);
        $this->user = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->user->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);

        $year = FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
        app(FinancialYearContext::class)->set($year);

        ChartOfAccountsSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany();

        $this->employee = Employee::create([
            'employee_code' => 'EMP-001',
            'name' => 'Bilal Ahmed',
            'email' => 'bilal@example.com',
            'base_salary_minor' => 10000000, // 100,000.00
            'is_active' => true,
        ]);

        $this->loanService = app(EmployeeLoanService::class);
        $this->payrollService = app(PayrollService::class);
    }

    public function test_employee_loan_disbursement_and_payroll_deduction_reconcile_one_to_one(): void
    {
        // 1. Disburse loan of 20,000.00 with 10,000.00 monthly installment
        $loan = $this->loanService->disburse([
            'employee_id' => $this->employee->id,
            'disbursed_date' => '2026-07-05',
            'principal' => '20000.00',
            'installment' => '10000.00',
            'payment_method' => 'bank_transfer',
        ], $this->user->id);

        $this->assertSame(2000000, $loan->remaining_minor);
        $this->assertSame(2000000, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));
        $this->assertSame(-2000000, $this->accountNet(SystemAccountTag::BANK_MAIN));

        // 2. Month 1 Payroll: Gross 100,000 -> Deduct 10,000 loan -> Net Payable 90,000
        $run1 = $this->payrollService->postRun([
            'period_year' => 2026,
            'period_month' => 7,
            'posting_date' => '2026-07-31',
            'items' => [['employee_id' => $this->employee->id]],
        ], $this->user->id);

        $this->assertSame(10000000, $run1->total_gross_minor);
        $this->assertSame(1000000, $run1->total_loan_deduction_minor);
        $this->assertSame(9000000, $run1->total_net_payable_minor);
        $this->assertSame(1000000, $loan->fresh()->remaining_minor);
        $this->assertSame('ACTIVE', $loan->fresh()->status);

        // GL Sub-ledger reconciles 1:1 with loan remaining balance & net payable
        $this->assertSame(10000000, $this->accountNet(SystemAccountTag::SALARIES_EXPENSE));
        $this->assertSame(1000000, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));
        $this->assertSame(-9000000, $this->employeeAccountNet(SystemAccountTag::NET_SALARY_PAYABLE, $this->employee->id));

        // 3. Disburse Month 1 Payroll -> Net Salary Payable clears to 0
        $this->payrollService->payRun($run1, 'bank_transfer', '2026-07-31', $this->user->id);
        $this->assertSame(0, $this->employeeAccountNet(SystemAccountTag::NET_SALARY_PAYABLE, $this->employee->id));

        // 4. Month 2 Payroll: Deduct final 10,000 -> Loan becomes SETTLED & GL Loan Receivable = 0
        $run2 = $this->payrollService->postRun([
            'period_year' => 2026,
            'period_month' => 8,
            'posting_date' => '2026-08-31',
            'items' => [['employee_id' => $this->employee->id]],
        ], $this->user->id);

        $this->assertSame(0, $loan->fresh()->remaining_minor);
        $this->assertSame('SETTLED', $loan->fresh()->status);
        $this->assertSame(0, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));

        // 5. Reversing Month 2 unpaid payroll restores loan remaining to 10,000 & ACTIVE
        $this->payrollService->reverseRun($run2, 'Recalculate overtime', $this->user->id);
        $this->assertSame(1000000, $loan->fresh()->remaining_minor);
        $this->assertSame('ACTIVE', $loan->fresh()->status);
        $this->assertSame(1000000, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));
        $this->assertSame(0, $this->employeeAccountNet(SystemAccountTag::NET_SALARY_PAYABLE, $this->employee->id));
    }

    private function accountNet(SystemAccountTag $tag): int
    {
        $account = ChartOfAccount::byTag($tag);

        return (int) LedgerEntry::where('account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')
            ->value('net');
    }

    private function employeeAccountNet(SystemAccountTag $tag, int $employeeId): int
    {
        $account = ChartOfAccount::byTag($tag);

        return (int) LedgerEntry::where('account_id', $account->id)
            ->where('subledger_type', SubledgerType::EMPLOYEE->value)
            ->where('subledger_id', $employeeId)
            ->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')
            ->value('net');
    }
}
