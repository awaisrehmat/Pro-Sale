<?php

namespace Tests\Feature;

use App\Models\{Company, Customer, FinancialYear, Group, Product, Supplier, User};
use App\Services\Pdf\VoucherPdfService;
use App\Tenancy\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Company $company;

    private User $groupAdmin;

    private Supplier $supplier;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::create(['name' => 'Test Group', 'code' => 'TEST']);
        $this->company = Company::create(['group_id' => $this->group->id, 'name' => 'Alpha Co', 'code' => 'ALPHA']);
        $this->groupAdmin = User::factory()->create([
            'group_id' => $this->group->id,
            'is_group_admin' => true,
            'is_active' => true,
        ]);
        $this->groupAdmin->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);
        $this->withHeader('X-Company-ID', (string) $this->company->id);

        $permissions = [
            'dashboard.view', 'products.view', 'products.manage',
            'suppliers.view', 'suppliers.manage', 'customers.view', 'customers.manage',
            'purchases.view', 'purchases.create', 'purchases.cancel',
            'sales.view', 'sales.create', 'sales.cancel',
            'stock.view', 'stock.adjust', 'payments.view', 'payments.create',
            'expenses.view', 'expenses.create', 'expenses.cancel', 'expenses.manage',
            'financial_years.manage', 'reports.view', 'reports.consolidated',
            'users.manage', 'settings.manage', 'companies.manage',
        ];
        foreach ($permissions as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        $adminRole = Role::create(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $adminRole->givePermissionTo($permissions);
        Role::create(['name' => 'Operator', 'guard_name' => 'sanctum']);
        $this->groupAdmin->assignRole($adminRole);

        Sanctum::actingAs($this->groupAdmin);
        $this->supplier = Supplier::create(['name' => 'Supplier A', 'opening_balance' => 0, 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Customer A', 'opening_balance' => 0, 'is_active' => true]);
        $this->product = Product::create([
            'name' => 'Widget',
            'sku' => 'W-100',
            'unit' => 'pc',
            'purchase_price' => 10,
            'sale_price' => 100,
            'average_cost' => 0,
            'minimum_stock_level' => 2,
            'current_stock' => 0,
            'is_active' => true,
        ]);
    }

    public function test_login_rate_limiting_and_inactive_user_blocking(): void
    {
        $inactive = User::factory()->create([
            'group_id' => $this->group->id,
            'email' => 'inactive@example.com',
            'password' => 'Secret123',
            'is_active' => false,
        ]);
        $inactive->companies()->attach($this->company);

        // Inactive user cannot access protected endpoints even if authenticated
        Sanctum::actingAs($inactive);
        $this->getJson('/api/user')->assertForbidden();

        // Rate limiting triggers after 10 bad login attempts for same email + IP
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', ['email' => 'brute@example.com', 'password' => 'wrong'])
                ->assertUnprocessable();
        }
        $this->postJson('/api/login', ['email' => 'brute@example.com', 'password' => 'wrong'])
            ->assertTooManyRequests();
    }

    public function test_product_sort_rejects_untrusted_columns_safely(): void
    {
        $this->getJson('/api/products?sort=id;DROP TABLE products--&direction=invalid&per_page=999999')
            ->assertOk()
            ->assertJsonPath('data.per_page', 500)
            ->assertJsonPath('data.data.0.sku', 'W-100');
    }

    public function test_non_group_admin_cannot_escalate_privileges_or_assign_unowned_companies(): void
    {
        $otherCompany = Company::create(['group_id' => $this->group->id, 'name' => 'Beta Co', 'code' => 'BETA']);
        $companyAdmin = User::factory()->create([
            'group_id' => $this->group->id,
            'is_group_admin' => false,
            'is_active' => true,
        ]);
        $companyAdmin->companies()->attach($this->company);
        $companyAdmin->assignRole(Role::where('name', 'Administrator')->where('guard_name', 'sanctum')->first());

        Sanctum::actingAs($companyAdmin);

        // Cannot assign user to a company the actor does not belong to
        $this->postJson('/api/users', [
            'name' => 'Sneaky User',
            'email' => 'sneaky@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'role' => 'Operator',
            'is_active' => true,
            'company_ids' => [$otherCompany->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('company_ids.0');

        // Cannot edit a group administrator
        $this->putJson('/api/users/'.$this->groupAdmin->id, [
            'name' => 'Hijacked',
            'email' => $this->groupAdmin->email,
            'role' => 'Operator',
            'is_active' => false,
            'company_ids' => [$this->company->id],
        ])->assertForbidden();
    }

    public function test_stock_valuation_uses_weighted_average_cost_consistently(): void
    {
        $this->postJson('/api/purchases', [
            'purchase_date' => '2026-07-20',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'discount' => 0,
            'additional_cost' => 0,
            'paid_amount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 10, 'discount' => 0]],
        ])->assertCreated();

        $firstPurchase = $this->postJson('/api/purchases', [
            'purchase_date' => '2026-07-21',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'discount' => 0,
            'additional_cost' => 0,
            'paid_amount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 1000, 'discount' => 0]],
        ])->assertCreated()->json('data');

        // Weighted average = (10*10 + 1*1000) / 11 = 100.00; value = 1100.00 (NOT 11000.00!)
        $this->assertEquals(100.0, (float) $this->product->fresh()->average_cost);
        $this->getJson('/api/reports/stock')
            ->assertOk()
            ->assertJsonPath('data.rows.0.average_cost', 100)
            ->assertJsonPath('data.rows.0.stock_value', 1100)
            ->assertJsonPath('data.summary.stock_value', 1100);

        $yearId = $this->getJson('/api/financial-years')->json('data.current.id');
        $this->getJson('/api/financial-years/'.$yearId.'/preview')
            ->assertOk()
            ->assertJsonPath('data.balances.summary.inventory_value', 1100);

        // Cancelling the second purchase restores exact cost of 10.00
        $this->postJson('/api/purchases/'.$firstPurchase['id'].'/cancel')->assertOk();
        $this->assertEquals(10.0, (float) $this->product->fresh()->average_cost);
    }

    public function test_profit_report_deducts_discounts_and_sales_report_excludes_cancelled_from_summary(): void
    {
        $this->postJson('/api/purchases', [
            'purchase_date' => '2026-07-20',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'discount' => 0,
            'additional_cost' => 0,
            'paid_amount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 20, 'unit_price' => 50, 'discount' => 0]],
        ])->assertCreated();

        // Sale 1: subtotal 1000, header discount 200 => net revenue 800, COGS 500, gross profit 300 (37.5%)
        $this->postJson('/api/sales', [
            'sale_date' => '2026-07-21',
            'customer_id' => $this->customer->id,
            'payment_method' => 'cash',
            'discount' => 200,
            'tax' => 0,
            'paid_amount' => 800,
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 100, 'discount' => 0]],
        ])->assertCreated();

        // Sale 2: 500, then cancelled
        $sale2 = $this->postJson('/api/sales', [
            'sale_date' => '2026-07-22',
            'customer_id' => $this->customer->id,
            'payment_method' => 'cash',
            'discount' => 0,
            'tax' => 0,
            'paid_amount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_price' => 100, 'discount' => 0]],
        ])->assertCreated()->json('data');

        $this->postJson('/api/sales/'.$sale2['id'].'/cancel')->assertOk();

        $this->getJson('/api/reports/profit')
            ->assertOk()
            ->assertJsonPath('data.summary.revenue', 800)
            ->assertJsonPath('data.summary.cogs', 500)
            ->assertJsonPath('data.summary.gross_profit', 300)
            ->assertJsonPath('data.summary.margin_percent', 37.5);

        $this->getJson('/api/reports/sales')
            ->assertOk()
            ->assertJsonPath('data.summary.transactions', 1)
            ->assertJsonPath('data.summary.grand_total', 800)
            ->assertJsonPath('data.summary.cancelled', 1);
    }

    public function test_negative_invoice_totals_are_rejected(): void
    {
        $this->postJson('/api/purchases', [
            'purchase_date' => '2026-07-20',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'discount' => 0,
            'additional_cost' => 0,
            'paid_amount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 10, 'discount' => 25]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.discount');

        $this->postJson('/api/purchases', [
            'purchase_date' => '2026-07-20',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'discount' => 50,
            'additional_cost' => 0,
            'paid_amount' => 0,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 10, 'discount' => 0]],
        ])->assertUnprocessable()->assertJsonValidationErrors('discount');
    }

    public function test_voucher_amount_in_words_has_no_trailing_zero(): void
    {
        $service = new VoucherPdfService;
        $method = new ReflectionMethod($service, 'amountInWords');
        $method->setAccessible(true);

        $this->assertSame('Pakistani Rupees Five Hundred Only', $method->invoke($service, 500.0, 'PKR'));
        $this->assertSame('Pakistani Rupees One Thousand Only', $method->invoke($service, 1000.0, 'PKR'));
        $this->assertSame('Pakistani Rupees Twenty Five Thousand and Fifty Paisa Only', $method->invoke($service, 25000.50, 'PKR'));
        $this->assertSame('USD One Million Only', $method->invoke($service, 1000000.0, 'USD'));
    }

    public function test_parties_support_per_page_and_active_filtering(): void
    {
        for ($i = 1; $i <= 18; $i++) {
            Customer::create(['name' => "Customer {$i}", 'opening_balance' => 0, 'is_active' => true]);
        }
        Customer::create(['name' => 'Inactive Customer', 'opening_balance' => 0, 'is_active' => false]);

        $this->getJson('/api/customers?per_page=100&active=1')
            ->assertOk()
            ->assertJsonPath('data.total', 19)
            ->assertJsonCount(19, 'data.data');
    }

    public function test_consolidated_report_skips_companies_missing_historical_financial_year(): void
    {
        FinancialYear::create([
            'name' => '2024-2025',
            'start_date' => '2024-07-01',
            'end_date' => '2025-06-30',
            'status' => 'closed',
        ]);

        $newerCompany = Company::create(['group_id' => $this->group->id, 'name' => 'Newer Co', 'code' => 'NEW']);
        $this->groupAdmin->companies()->attach($newerCompany);

        $this->getJson('/api/reports-consolidated/purchases?financial_year_name=2024-2025')
            ->assertOk()
            ->assertJsonPath('data.consolidated', true);
    }

    public function test_public_company_profile_reads_config_app_name(): void
    {
        config(['app.name' => 'Pro-Sale Enterprise']);
        $this->getJson('/api/company-profile')
            ->assertOk()
            ->assertJsonPath('data.company_name', 'Pro-Sale Enterprise');
    }
}
