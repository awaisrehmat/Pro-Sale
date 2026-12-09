<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Models\{ChartOfAccount, Company, Customer, ExpenseCategory, Group, Product, Supplier, User};
use App\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class SalesAndGlApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Supplier $supplier;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'GL Group', 'code' => 'GLG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'GL Co', 'code' => 'GLCO']);
        $this->user = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->user->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);
        $this->withHeader('X-Company-ID', (string) $this->company->id);

        $permissions = [
            'dashboard.view', 'products.view', 'products.manage',
            'suppliers.view', 'suppliers.manage', 'customers.view', 'customers.manage',
            'purchases.view', 'purchases.create', 'purchases.cancel',
            'sales.view', 'sales.create', 'sales.cancel',
            'stock.view', 'stock.adjust', 'payments.view', 'payments.create',
            'expenses.view', 'expenses.create', 'expenses.cancel', 'expenses.manage',
            'financial_years.manage', 'fiscal_periods.manage', 'fiscal_periods.post_soft_closed',
            'gl.view', 'gl.manage_coa', 'gl.manual_journal', 'gl.reverse',
            'procurement.manage', 'payroll.manage',
            'reports.view', 'reports.consolidated', 'users.manage', 'settings.manage', 'companies.manage',
        ];
        foreach ($permissions as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        $role = Role::create(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $role->givePermissionTo($permissions);
        $this->user->assignRole($role);
        Sanctum::actingAs($this->user);

        $this->supplier = Supplier::create(['name' => 'Prime Vendor', 'opening_balance' => 0, 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Prime Buyer', 'opening_balance' => 0, 'is_active' => true]);
        $this->product = Product::create([
            'name' => 'Laser Printer',
            'sku' => 'LP-100',
            'unit' => 'pc',
            'purchase_price' => 50,
            'sale_price' => 100,
            'average_cost' => 0,
            'minimum_stock_level' => 2,
            'current_stock' => 0,
            'is_active' => true,
        ]);
    }

    public function test_operational_flows_post_balanced_gl_and_reconcile_statements(): void
    {
        // 1. Purchase 10 @ 50 = 500 (paid 200 cash)
        $this->postJson('/api/purchases', [
            'purchase_date' => '2026-07-10',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'discount' => 0,
            'additional_cost' => 0,
            'paid_amount' => 200,
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 50, 'discount' => 0]],
        ])->assertCreated();

        // 2. Sale 4 @ 100 = subtotal 400, discount 40, tax 36 => grand_total 396 (paid 396 bank)
        $this->postJson('/api/sales', [
            'sale_date' => '2026-07-12',
            'customer_id' => $this->customer->id,
            'payment_method' => 'bank_transfer',
            'discount' => 40,
            'tax' => 36,
            'paid_amount' => 396,
            'items' => [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 100, 'discount' => 0]],
        ])->assertCreated();

        // 3. Operating Expense 50 cash
        $category = ExpenseCategory::create(['name' => 'Utilities', 'is_active' => true]);
        $this->postJson('/api/expenses', [
            'expense_date' => '2026-07-15',
            'expense_category_id' => $category->id,
            'payee_name' => 'Power Corp',
            'amount' => 50,
            'payment_method' => 'cash',
        ])->assertCreated();

        // Trial Balance must be balanced (delta = 0)
        $this->getJson('/api/gl/trial-balance')
            ->assertOk()
            ->assertJsonPath('data.summary.is_balanced', true)
            ->assertJsonPath('data.summary.delta_minor', 0);

        // Income Statement: Net Revenue = 400 - 40 = 360.00, COGS = 4*50 = 200.00, Gross = 160.00, Expenses = 50.00, Net = 110.00
        $this->getJson('/api/gl/income-statement?date_from=2026-07-01&date_to=2026-07-31')
            ->assertOk()
            ->assertJsonPath('data.summary.revenue', '360.00')
            ->assertJsonPath('data.summary.cogs', '200.00')
            ->assertJsonPath('data.summary.gross_profit', '160.00')
            ->assertJsonPath('data.summary.operating_expenses', '50.00')
            ->assertJsonPath('data.summary.net_profit', '110.00');

        // Balance Sheet: Assets === Liabilities + Equity + Current Earnings
        $this->getJson('/api/gl/balance-sheet?as_of=2026-07-31')
            ->assertOk()
            ->assertJsonPath('data.summary.is_balanced', true);

        // Reconciliation: zero-sum, GRNI=0, loans=0, subledgers complete, hash chain valid
        $this->getJson('/api/gl/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.healthy', true)
            ->assertJsonPath('data.hash_chain.is_valid', true);
    }

    public function test_manual_journal_api_enforces_balance_control_accounts_idempotency_and_period_lock(): void
    {
        $this->getJson('/api/chart-of-accounts')->assertOk();
        $cash = ChartOfAccount::byTag(SystemAccountTag::CASH_MAIN);
        $expense = ChartOfAccount::byTag(SystemAccountTag::OPERATING_EXPENSE_DEFAULT);
        $ap = ChartOfAccount::byTag(SystemAccountTag::AP_CONTROL);

        // Unbalanced rejected (422)
        $this->postJson('/api/gl/journals', [
            'posting_date' => '2026-07-10',
            'idempotency_key' => 'api:man:unbal',
            'description' => 'Bad entry',
            'lines' => [
                ['account_id' => $expense->id, 'entry_type' => 'D', 'amount' => 100],
                ['account_id' => $cash->id, 'entry_type' => 'C', 'amount' => 90],
            ],
        ])->assertUnprocessable();

        // Manual posting to AP Control rejected (422)
        $this->postJson('/api/gl/journals', [
            'posting_date' => '2026-07-10',
            'idempotency_key' => 'api:man:ctrl',
            'description' => 'Control violation',
            'lines' => [
                ['account_id' => $expense->id, 'entry_type' => 'D', 'amount' => 100],
                ['account_id' => $ap->id, 'entry_type' => 'C', 'amount' => 100, 'subledger_type' => 'VENDOR', 'subledger_id' => $this->supplier->id],
            ],
        ])->assertUnprocessable();

        // Valid manual journal posts cleanly
        $payload = [
            'posting_date' => '2026-07-10',
            'idempotency_key' => 'api:man:ok:1',
            'description' => 'Office petty cash adjustment',
            'lines' => [
                ['account_id' => $expense->id, 'entry_type' => 'D', 'amount' => 75.50],
                ['account_id' => $cash->id, 'entry_type' => 'C', 'amount' => 75.50],
            ],
        ];
        $created = $this->postJson('/api/gl/journals', $payload)->assertCreated()->json('data');

        // Same key + different amount -> 409 Conflict
        $payload['lines'][0]['amount'] = 80;
        $payload['lines'][1]['amount'] = 80;
        $this->postJson('/api/gl/journals', $payload)->assertStatus(409);

        // Reverse via API
        $this->postJson('/api/gl/transactions/'.$created['id'].'/reverse', ['reason' => 'Correction'])
            ->assertCreated()
            ->assertJsonPath('data.reversal_of_transaction_id', $created['id']);

        // Lock July 2026 period -> subsequent posting fails (422)
        $periods = $this->getJson('/api/fiscal-periods')->assertOk()->json('data');
        $july = collect($periods)->first(fn ($p) => $p['year'] === 2026 && $p['month'] === 7);
        $this->postJson('/api/fiscal-periods/'.$july['id'].'/lock')->assertOk()->assertJsonPath('data.status', 'LOCKED');

        $this->postJson('/api/gl/journals', [
            'posting_date' => '2026-07-25',
            'idempotency_key' => 'api:man:locked',
            'description' => 'Locked period attempt',
            'lines' => [
                ['account_id' => $expense->id, 'entry_type' => 'D', 'amount' => 25],
                ['account_id' => $cash->id, 'entry_type' => 'C', 'amount' => 25],
            ],
        ])->assertUnprocessable();
    }

    public function test_procurement_and_payroll_http_endpoints_work_end_to_end(): void
    {
        $po = $this->postJson('/api/purchase-orders', [
            'order_date' => '2026-07-10',
            'supplier_id' => $this->supplier->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 50]],
        ])->assertCreated()->json('data');

        $this->postJson('/api/purchase-orders/'.$po['id'].'/approve')->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $grn = $this->postJson('/api/receiving-orders', [
            'purchase_order_id' => $po['id'],
            'received_date' => '2026-07-11',
            'items' => [['purchase_order_item_id' => $po['items'][0]['id'], 'received_qty' => 2]],
        ])->assertCreated()->json('data');

        $this->postJson('/api/vendor-invoices', [
            'receiving_order_id' => $grn['id'],
            'supplier_invoice_number' => 'API-INV-1',
            'invoice_date' => '2026-07-12',
            'items' => [['receiving_order_item_id' => $grn['items'][0]['id'], 'invoiced_qty' => 2, 'invoice_unit_price' => 52]],
        ])->assertCreated()->assertJsonPath('data.variance_minor', 400);

        $emp = $this->postJson('/api/employees', [
            'employee_code' => 'E-101',
            'name' => 'Amina Khan',
            'base_salary' => 50000,
        ])->assertCreated()->json('data');

        $this->postJson('/api/employee-loans', [
            'employee_id' => $emp['id'],
            'disbursed_date' => '2026-07-05',
            'principal' => 10000,
            'installment' => 2500,
            'payment_method' => 'bank_transfer',
        ])->assertCreated();

        $this->postJson('/api/payroll-runs', [
            'period_year' => 2026,
            'period_month' => 7,
            'posting_date' => '2026-07-31',
            'items' => [['employee_id' => $emp['id']]],
        ])->assertCreated()
            ->assertJsonPath('data.total_loan_deduction_minor', 250000)
            ->assertJsonPath('data.total_net_payable_minor', 4750000);

        $this->getJson('/api/gl/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.healthy', true)
            ->assertJsonPath('data.grni_reconciliation.is_reconciled', true)
            ->assertJsonPath('data.employee_loans_reconciliation.is_reconciled', true);
    }
}
