<?php

namespace Database\Seeders;

use App\Models\{Company, Customer, ExpenseCategory, Group, UnitOfMeasurement, User};
use App\Services\FinancialYearService;
use App\Tenancy\CompanyContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

/**
 * Clean Production Bootstrap Seeder.
 *
 * Usage:
 *   php artisan db:seed --class=ProductionInitSeeder
 *
 * Safe to re-run: creates roles, permissions, default UOMs, standard COA,
 * posting rules, and a single configurable company using firstOrCreate.
 * Never seeds demo records and never overwrites an existing admin password.
 */
class ProductionInitSeeder extends Seeder
{
    public function run(): void
    {
        $groupCode = strtoupper(trim((string) env('PRODUCTION_GROUP_CODE', 'MAIN')));
        $groupName = trim((string) env('PRODUCTION_GROUP_NAME', 'Enterprise Group'));
        $companyCode = strtoupper(trim((string) env('PRODUCTION_COMPANY_CODE', 'MAIN')));
        $companyName = trim((string) env('PRODUCTION_COMPANY_NAME', 'Main Company'));

        $group = Group::firstOrCreate(['code' => $groupCode], ['name' => $groupName, 'is_active' => true]);
        $company = Company::firstOrCreate(
            ['group_id' => $group->id, 'code' => $companyCode],
            ['name' => $companyName, 'is_active' => true]
        );

        $this->seedRolesAndPermissions();

        $adminEmail = trim((string) env('PRODUCTION_ADMIN_EMAIL', ''));
        $adminPassword = (string) env('PRODUCTION_ADMIN_PASSWORD', '');
        if ($adminEmail !== '' && ! User::where('email', $adminEmail)->exists()) {
            if (strlen($adminPassword) < 10) {
                throw new \RuntimeException('PRODUCTION_ADMIN_PASSWORD must be at least 10 characters.');
            }
            $admin = User::create([
                'group_id' => $group->id,
                'name' => trim((string) env('PRODUCTION_ADMIN_NAME', 'System Administrator')),
                'email' => $adminEmail,
                'password' => $adminPassword,
                'is_group_admin' => true,
                'is_active' => true,
            ]);
            $admin->syncRoles([Role::where('name', 'Administrator')->where('guard_name', 'sanctum')->firstOrFail()]);
            $admin->companies()->syncWithoutDetaching([$company->id]);
        }

        app(CompanyContext::class)->set($company);
        app(FinancialYearService::class)->ensureCurrent($company);

        Customer::firstOrCreate(['is_walk_in' => true], ['name' => 'Walk-in Customer', 'opening_balance' => 0, 'is_active' => true]);

        foreach ([
            'app_name' => $company->name,
            'company_name' => $company->name,
            'company_tagline' => 'Enterprise Resource Planning',
            'company_address' => '',
            'company_phone' => '',
            'company_email' => '',
            'company_website' => '',
            'company_tax_number' => '',
            'company_logo' => '',
            'currency' => 'PKR',
            'quantity_precision' => '3',
        ] as $key => $value) {
            DB::table('settings')->insertOrIgnore([
                'company_id' => $company->id,
                'key' => $key,
                'value' => $value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ([
            ['Piece', 'pc', 0], ['Kilogram', 'kg', 3], ['Gram', 'g', 3], ['Litre', 'L', 3],
            ['Metre', 'm', 3], ['Box', 'box', 0], ['Pack', 'pack', 0], ['Carton', 'ctn', 0],
        ] as [$name, $symbol, $places]) {
            UnitOfMeasurement::firstOrCreate(['symbol' => $symbol], ['name' => $name, 'decimal_places' => $places, 'is_active' => true]);
        }

        foreach (['Rent', 'Utilities', 'Salaries & Wages', 'Transport & Fuel', 'Office Supplies', 'Repairs & Maintenance', 'Bank Charges', 'Professional Fees', 'Miscellaneous'] as $name) {
            ExpenseCategory::firstOrCreate(['name' => $name], ['is_active' => true]);
        }

        ChartOfAccountsSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany();
    }

    private function seedRolesAndPermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = [
            'dashboard.view',
            'products.view', 'products.manage',
            'suppliers.view', 'suppliers.manage',
            'customers.view', 'customers.manage',
            'purchases.view', 'purchases.create', 'purchases.cancel',
            'sales.view', 'sales.create', 'sales.cancel',
            'stock.view', 'stock.adjust',
            'payments.view', 'payments.create',
            'expenses.view', 'expenses.create', 'expenses.cancel', 'expenses.manage',
            'financial_years.manage',
            'fiscal_periods.manage', 'fiscal_periods.post_soft_closed',
            'gl.view', 'gl.manage_coa', 'gl.manual_journal', 'gl.reverse',
            'procurement.manage', 'payroll.manage',
            'hr.view', 'hr.manage', 'hr.settings', 'hr.attendance', 'hr.leaves', 'hr.leaves.approve', 'hr.discipline', 'hr.reports', 'hr.ess',
            'reports.view',
            'users.manage',
            'settings.manage',
            'companies.manage', 'reports.consolidated',
        ];
        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'sanctum']);
        }
        $administratorRole = Role::firstOrCreate(['name' => 'Administrator', 'guard_name' => 'sanctum']);
        $managerRole = Role::firstOrCreate(['name' => 'Manager', 'guard_name' => 'sanctum']);
        $operatorRole = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'sanctum']);
        $employeeRole = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'sanctum']);

        $administratorRole->syncPermissions(Permission::where('guard_name', 'sanctum')->get());
        $managerRole->syncPermissions(array_values(array_diff($permissions, [
            'users.manage', 'settings.manage', 'financial_years.manage',
            'companies.manage', 'reports.consolidated', 'gl.manage_coa', 'fiscal_periods.manage',
        ])));
        $operatorRole->syncPermissions([
            'dashboard.view', 'products.view', 'suppliers.view', 'customers.view',
            'purchases.view', 'purchases.create', 'sales.view', 'sales.create',
            'stock.view', 'payments.view', 'payments.create', 'expenses.view', 'expenses.create', 'reports.view',
        ]);
        $employeeRole->syncPermissions(['hr.ess']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
