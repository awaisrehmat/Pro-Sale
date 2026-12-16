<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\{SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService};
use App\Models\{ChartOfAccount, Company, Employee, EmployeeLoanRepayment, FinancialYear, Group, LedgerEntry, User};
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

    public function test_manual_only_loan_skips_payroll_and_reconciles_manual_repayments_and_reversal(): void
    {
        // 1. Disburse MANUAL-only loan of 30,000 (should NEVER auto-deduct in payroll)
        $loan = $this->loanService->disburse([
            'employee_id' => $this->employee->id,
            'loan_type' => 'LOAN',
            'repayment_mode' => 'MANUAL',
            'disbursed_date' => '2026-07-05',
            'principal' => '30000.00',
            'payment_method' => 'bank_transfer',
            'notes' => 'Direct cash-repayable personal loan',
        ], $this->user->id);

        $this->assertSame('MANUAL', $loan->repayment_mode);
        $this->assertSame(3000000, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));

        // 2. Post July payroll -> MANUAL loan must NOT be auto-deducted
        $run = $this->payrollService->postRun([
            'period_year' => 2026,
            'period_month' => 7,
            'posting_date' => '2026-07-31',
            'items' => [['employee_id' => $this->employee->id]],
        ], $this->user->id);

        $this->assertSame(0, $run->total_loan_deduction_minor);
        $this->assertSame(3000000, $loan->fresh()->remaining_minor);

        // 3. Employee pays 12,000 manually in Cash -> DR Cash / CR Employee Loans Receivable
        $rep1 = $this->loanService->recordManualRepayment($loan, [
            'repayment_date' => '2026-07-20',
            'amount' => '12000.00',
            'payment_method' => 'cash',
            'reference_number' => 'CASH-RCPT-101',
            'notes' => 'Partial manual cash payoff',
        ], $this->user->id);

        $this->assertSame('MANUAL', $rep1->source);
        $this->assertSame('POSTED', $rep1->status);
        $this->assertSame(1800000, $loan->fresh()->remaining_minor);
        $this->assertSame(1200000, $loan->fresh()->total_repaid_minor);
        $this->assertSame(1200000, $this->accountNet(SystemAccountTag::CASH_MAIN));
        $this->assertSame(1800000, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));

        // 4. Employee pays remaining 18,000 via Bank Transfer -> Loan settles cleanly to 0
        $rep2 = $this->loanService->recordManualRepayment($loan, [
            'repayment_date' => '2026-08-05',
            'amount' => '18000.00',
            'payment_method' => 'bank_transfer',
            'reference_number' => 'BANK-SLIP-202',
        ], $this->user->id);

        $this->assertSame('SETTLED', $loan->fresh()->status);
        $this->assertSame(0, $loan->fresh()->remaining_minor);
        $this->assertSame(3000000, $loan->fresh()->total_repaid_minor);
        $this->assertSame(0, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));

        // 5. Reverse second manual repayment -> restores 18,000 balance & mirrors GL
        $this->loanService->reverseRepayment($rep2, 'Bounced bank deposit', $this->user->id);
        $this->assertSame('REVERSED', $rep2->fresh()->status);
        $this->assertSame('ACTIVE', $loan->fresh()->status);
        $this->assertSame(1800000, $loan->fresh()->remaining_minor);
        $this->assertSame(1200000, $loan->fresh()->total_repaid_minor);
        $this->assertSame(1800000, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));

        // 6. Full GL reconciliation remains 100% healthy
        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy']);
    }

    public function test_salary_advance_auto_recovers_in_target_month_and_logs_payroll_repayment(): void
    {
        // Disburse a Salary Advance of 25,000 targeted for August 2026 salary (ADV-...)
        $adv = $this->loanService->disburse([
            'employee_id' => $this->employee->id,
            'loan_type' => 'SALARY_ADVANCE',
            'repayment_mode' => 'BOTH',
            'target_period_year' => 2026,
            'target_period_month' => 8,
            'disbursed_date' => '2026-07-25',
            'principal' => '25000.00',
            'payment_method' => 'cash',
            'notes' => 'Mid-month emergency salary advance',
        ], $this->user->id);

        $this->assertStringStartsWith('ADV', $adv->loan_number);
        $this->assertSame('SALARY_ADVANCE', $adv->loan_type);
        $this->assertSame(2500000, $adv->installment_minor);

        // Employee pays 5,000 back early in cash -> 20,000 left for August salary
        $this->loanService->recordManualRepayment($adv, [
            'repayment_date' => '2026-08-02',
            'amount' => '5000.00',
            'payment_method' => 'cash',
        ], $this->user->id);
        $this->assertSame(2000000, $adv->fresh()->remaining_minor);

        // Generate & Finance-approve August 2026 payroll -> auto-deducts remaining 20,000 & settles advance!
        $run = $this->payrollService->generateMonthlyRun([
            'period_year' => 2026,
            'period_month' => 8,
            'posting_date' => '2026-08-31',
        ], $this->user->id);
        $this->payrollService->financeApproveRun($run, $this->user->id);

        $this->assertSame('SETTLED', $adv->fresh()->status);
        $this->assertSame(0, $adv->fresh()->remaining_minor);
        $this->assertSame(2500000, $adv->fresh()->total_repaid_minor);
        $this->assertSame(0, $this->employeeAccountNet(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, $this->employee->id));

        // Unified repayment ledger contains 1 MANUAL + 1 PAYROLL row
        $sources = EmployeeLoanRepayment::where('employee_loan_id', $adv->id)
            ->orderBy('id')
            ->pluck('source')
            ->all();
        $this->assertSame(['MANUAL', 'PAYROLL'], $sources);

        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy']);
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
