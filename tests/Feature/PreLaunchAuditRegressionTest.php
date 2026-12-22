<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\Services\{FinancialStatementService, LedgerReconciliationService};
use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService};
use App\Models\{ChartOfAccount, Company, Customer, Employee, FinancialYear, Group, HrLeaveType, LedgerEntry, Product, Sale, SalesOrder, Supplier, Transaction, UnitOfMeasurement, User};
use App\Services\{FinancialYearService, PaymentService, PurchaseService};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, DatabaseSeeder, HrFoundationSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PreLaunchAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $company;

    private FinancialYear $fy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->company = Company::where('code', 'MAIN')->firstOrFail();
        app(CompanyContext::class)->set($this->company);

        $this->fy = FinancialYear::where('company_id', $this->company->id)->where('status', 'active')->firstOrFail();
        app(FinancialYearContext::class)->set($this->fy);
        ChartOfAccountsSeeder::seedForActiveCompany();
        HrFoundationSeeder::seedForActiveCompany();
        Sanctum::actingAs($this->admin);
    }

    private function headers(): array
    {
        return [
            'X-Company-Id' => (string) $this->company->id,
            'X-Financial-Year-Id' => (string) $this->fy->id,
        ];
    }

    public function test_p0_crash_fixes_tenant_isolation_and_security_guards(): void
    {
        // 1. Payroll salaries with payroll_session_id no longer crashes
        $this->withHeaders($this->headers())
            ->getJson('/api/payroll/salaries?payroll_session_id=999')
            ->assertOk();

        // 2. Employee loan repayments endpoint uses journal_number without SQL crash
        $emp = Employee::create([
            'employee_code' => 'EMP-901',
            'name' => 'Audit Test Staff',
            'status' => 'ACTIVE',
            'is_active' => true,
            'base_salary_minor' => 10000000,
            'payment_mode' => 'BANK',
        ]);
        $loan = app(EmployeeLoanService::class)->disburse([
            'employee_id' => $emp->id,
            'loan_type' => 'LOAN',
            'repayment_mode' => 'BOTH',
            'disbursed_date' => $this->fy->start_date->toDateString(),
            'principal' => 20000,
            'installment' => 5000,
            'payment_method' => 'bank_transfer',
        ], $this->admin->id);

        $this->withHeaders($this->headers())
            ->getJson("/api/employee-loans/{$loan->id}/repayments")
            ->assertOk();

        // 3. Activity logs with user_id filter no longer crashes on HrFinalSettlement.created_by,
        // and users list excludes users from other groups
        $otherGroup = Group::create(['code' => 'EXT', 'name' => 'External Group', 'is_active' => true]);
        $outsider = User::create([
            'group_id' => $otherGroup->id,
            'name' => 'External Tenant User',
            'email' => 'outsider@external.test',
            'password' => 'SecretPass123!',
            'is_active' => true,
        ]);

        $logsRes = $this->withHeaders($this->headers())
            ->getJson('/api/activity-logs?user_id='.$this->admin->id)
            ->assertOk();
        $userEmails = collect($logsRes->json('data.users'))->pluck('email')->all();
        $this->assertNotContains('outsider@external.test', $userEmails);

        // 4. System-tagged COA account cannot be deactivated
        $apAcc = ChartOfAccount::byTag(SystemAccountTag::AP_CONTROL);
        $this->withHeaders($this->headers())
            ->putJson("/api/chart-of-accounts/{$apAcc->id}", [
                'name' => $apAcc->name,
                'is_active' => false,
            ])
            ->assertStatus(422);

        // 5. BioTime SSRF loopback/metadata URL blocked
        $this->withHeaders($this->headers())
            ->postJson('/api/hr/settings/biometric-devices', [
                'name' => 'SSRF Probe',
                'protocol' => 'ZKTECO_BIOTIME',
                'base_url' => 'http://169.254.169.254/latest/meta-data',
            ])
            ->assertStatus(422);

        // 6. Non-group-admin Manager cannot access consolidated HR payroll report
        $manager = User::create([
            'group_id' => $this->admin->group_id,
            'name' => 'Branch Manager',
            'email' => 'branch.mgr@example.com',
            'password' => 'ManagerPass123!',
            'is_group_admin' => false,
            'is_active' => true,
        ]);
        $manager->assignRole(Role::where('name', 'Manager')->where('guard_name', 'sanctum')->firstOrFail());
        $manager->companies()->attach($this->company->id);
        Sanctum::actingAs($manager);

        $this->withHeaders($this->headers())
            ->getJson('/api/hr/reports-consolidated/workforce-payroll')
            ->assertStatus(403);
    }

    public function test_landed_purchase_cost_ar_credit_payment_sales_order_cancel_and_fy_closing_gl(): void
    {
        $date = $this->fy->start_date->toDateString();
        $uom = UnitOfMeasurement::firstOrFail();

        // 1. New product with opening_stock posts to OPENING_EQUITY (not P&L INVENTORY_ADJUSTMENT)
        $prodRes = $this->withHeaders($this->headers())->postJson('/api/products', [
            'name' => 'Precision Valve',
            'sku' => 'PV-900',
            'unit_of_measurement_id' => $uom->id,
            'purchase_price' => 1000,
            'sale_price' => 1500,
            'minimum_stock_level' => 2,
            'opening_stock' => 10,
            'is_active' => true,
        ])->assertCreated();
        $product = Product::findOrFail($prodRes->json('data.id'));

        $invAdjAcc = ChartOfAccount::byTag(SystemAccountTag::INVENTORY_ADJUSTMENT);
        $this->assertSame(0, (int) LedgerEntry::where('account_id', $invAdjAcc->id)->count());

        // 2. Direct Purchase with header discount (500) + additional_cost (750) keeps Book Stock === GL INVENTORY_ASSET
        $supplier = Supplier::create(['name' => 'Landed Cost Vendor', 'opening_balance' => 0, 'is_active' => true]);
        app(PurchaseService::class)->create([
            'purchase_date' => $date,
            'supplier_id' => $supplier->id,
            'payment_method' => 'bank_transfer',
            'discount' => 500,
            'additional_cost' => 750,
            'paid_amount' => 0,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 10, 'unit_price' => 1000, 'discount' => 0],
            ],
        ], $this->admin->id);

        $product->refresh();
        $bookVal = round((float) $product->current_stock * (float) $product->average_cost, 2);
        $invAcc = ChartOfAccount::byTag(SystemAccountTag::INVENTORY_ASSET);
        $glInv = round(((int) LedgerEntry::where('account_id', $invAcc->id)->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as n')->value('n')) / 100, 2);
        $this->assertEqualsWithDelta($glInv, $bookVal, 0.05);

        // 3. Sales Order -> Invoice -> Cancel reverts SalesOrder status back to CONFIRMED
        $customer = Customer::create(['name' => 'Apex Buyer', 'opening_balance' => 0, 'is_active' => true]);
        $soRes = $this->withHeaders($this->headers())->postJson('/api/sales-workflow/orders', [
            'customer_id' => $customer->id,
            'order_date' => $date,
            'auto_confirm' => true,
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_price' => 1500]],
        ])->assertCreated();
        $soId = $soRes->json('data.id');

        $so = SalesOrder::with('items')->findOrFail($soId);
        $invRes = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/orders/{$soId}/invoice", [
            'sale_date' => $date,
            'paid_amount' => 0,
            'payment_method' => 'bank_transfer',
            'items' => [['sales_order_item_id' => $so->items->first()->id, 'invoice_qty' => 4]],
        ])->assertCreated();
        $saleId = $invRes->json('data.id');
        $this->assertSame('INVOICED', $so->fresh()->status);

        $this->withHeaders($this->headers())->postJson("/api/sales/{$saleId}/cancel")->assertOk();
        $so->refresh();
        $this->assertSame('CONFIRMED', $so->status);
        $this->assertSame(0.0, (float) $so->items()->first()->invoiced_qty);

        // 4. Re-invoice, post partial AR_CREDIT sales return, then collect remaining via PaymentService
        $inv2Res = $this->withHeaders($this->headers())->postJson("/api/sales-workflow/orders/{$soId}/invoice", [
            'sale_date' => $date,
            'paid_amount' => 0,
            'payment_method' => 'bank_transfer',
            'items' => [['sales_order_item_id' => $so->items()->first()->id, 'invoice_qty' => 4]],
        ])->assertCreated();
        $sale2 = Sale::with('items')->findOrFail($inv2Res->json('data.id'));

        $this->withHeaders($this->headers())->postJson('/api/sales-workflow/returns', [
            'sale_id' => $sale2->id,
            'return_date' => $date,
            'refund_mode' => 'AR_CREDIT',
            'reason' => '1 unit returned',
            'items' => [['sale_item_id' => $sale2->items->first()->id, 'returned_qty' => 1, 'restock' => true]],
        ])->assertCreated();

        $sale2->refresh();
        $this->assertSame(4500.0, (float) $sale2->due_amount);

        app(PaymentService::class)->record([
            'payment_date' => $date,
            'payment_type' => 'customer_payment',
            'customer_id' => $customer->id,
            'sale_id' => $sale2->id,
            'amount' => 4500.00,
            'payment_method' => 'bank_transfer',
        ], $this->admin->id);

        $sale2->refresh();
        $this->assertSame(0.0, (float) $sale2->due_amount);
        $this->assertSame('paid', $sale2->payment_status);

        // 5. Fiscal Year Closing posts YEAR_END_CLOSING into RETAINED_EARNINGS while keeping P&L & Balance Sheet intact
        $this->travelTo($this->fy->end_date->copy()->addDay());
        $pnlBefore = app(FinancialStatementService::class)->incomeStatement(
            $this->fy->start_date->toDateString(),
            $this->fy->end_date->toDateString()
        );
        $netProfitBefore = $pnlBefore['summary']['net_profit_minor'];
        $this->assertGreaterThan(0, $netProfitBefore);

        app(FinancialYearService::class)->close($this->fy, $this->admin->id);

        $closingTx = Transaction::where('event_type', 'YEAR_END_CLOSING')->first();
        $this->assertNotNull($closingTx);

        $reAcc = ChartOfAccount::byTag(SystemAccountTag::RETAINED_EARNINGS);
        $retainedMinor = (int) LedgerEntry::where('account_id', $reAcc->id)
            ->selectRaw('COALESCE(SUM(credit_minor) - SUM(debit_minor), 0) as n')
            ->value('n');
        $this->assertSame($netProfitBefore, $retainedMinor);

        // Historical Income Statement excludes closing entry so closed-year P&L still reports earned profit
        $pnlAfter = app(FinancialStatementService::class)->incomeStatement(
            $this->fy->start_date->toDateString(),
            $this->fy->end_date->toDateString()
        );
        $this->assertSame($netProfitBefore, $pnlAfter['summary']['net_profit_minor']);

        // Balance Sheet stays 100% balanced after year-end close
        $bs = app(FinancialStatementService::class)->balanceSheet(now()->toDateString());
        $this->assertTrue($bs['summary']['is_balanced']);

        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy']);
        $this->assertSame(0, $recon['zero_sum']['delta_minor']);
        $this->assertTrue($recon['hash_chain']['is_valid']);
    }

    public function test_payroll_stage3_loan_clamping_and_partial_disbursement_reversal_guard(): void
    {
        $date = $this->fy->start_date->toDateString();
        $year = (int) $this->fy->start_date->format('Y');
        $month = (int) $this->fy->start_date->format('n');

        $empBank = Employee::create([
            'employee_code' => 'EMP-950',
            'name' => 'Bank Staff',
            'status' => 'ACTIVE',
            'is_active' => true,
            'base_salary_minor' => 8000000,
            'payment_mode' => 'BANK',
        ]);
        Employee::create([
            'employee_code' => 'EMP-951',
            'name' => 'Cash Staff',
            'status' => 'ACTIVE',
            'is_active' => true,
            'base_salary_minor' => 6000000,
            'payment_mode' => 'CASH',
        ]);

        // Disburse PKR 20,000 loan (10,000/mo installment)
        $loanService = app(EmployeeLoanService::class);
        $loan = $loanService->disburse([
            'employee_id' => $empBank->id,
            'loan_type' => 'LOAN',
            'repayment_mode' => 'BOTH',
            'disbursed_date' => $date,
            'principal' => 20000,
            'installment' => 10000,
            'payment_method' => 'bank_transfer',
        ], $this->admin->id);

        // Stage 1: Generate payroll (plans PKR 10,000 loan deduction)
        $payrollService = app(PayrollService::class);
        $run = $payrollService->generateMonthlyRun([
            'period_year' => $year,
            'period_month' => $month,
            'posting_date' => $date,
        ], $this->admin->id);

        // Before Stage 3, employee repays PKR 15,000 manually -> only PKR 5,000 remaining!
        $loanService->recordManualRepayment($loan, [
            'repayment_date' => $date,
            'amount' => 15000,
            'payment_method' => 'cash',
        ], $this->admin->id);

        // Stage 3: Finance Approve clamps deduction to PKR 5,000 AND keeps GL 1:1 reconciled!
        $run = $payrollService->financeApproveRun($run, $this->admin->id);
        $bankItem = $run->items->firstWhere('employee_id', $empBank->id);
        $this->assertSame(500000, (int) $bankItem->loan_deduction_minor);
        $this->assertSame('SETTLED', $loan->fresh()->status);

        $recon = app(LedgerReconciliationService::class)->reconcileActiveCompany();
        $this->assertTrue($recon['healthy']);
        $this->assertSame(0, $recon['employee_loans_reconciliation']['delta_minor']);

        // Stage 4: Disburse BANK channel only (run stays POSTED while CASH is pending)
        $run = $payrollService->distributeRun($run, 'bank_transfer', $date, $this->admin->id, 'BANK');
        $this->assertSame('POSTED', $run->status);

        // Guard: Attempting to reverse a partially-disbursed run MUST be blocked
        $this->withHeaders($this->headers())
            ->postJson("/api/payroll-runs/{$run->id}/reverse", ['reason' => 'Should fail'])
            ->assertStatus(422);
    }
}
