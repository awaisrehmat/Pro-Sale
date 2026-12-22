<?php

namespace Database\Seeders;

use App\Domain\Accounting\Enums\{AccountClass, NormalBalance, SubledgerType, SystemAccountTag};
use App\Models\{ChartOfAccount, Company};
use App\Tenancy\CompanyContext;
use Illuminate\Database\Seeder;

class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(CompanyContext::class);
        $original = $context->company();

        try {
            $companies = $original ? collect([$original]) : Company::orderBy('id')->get();
            foreach ($companies as $company) {
                $context->set($company);
                self::seedForActiveCompany();
            }
        } finally {
            if ($original) {
                $context->set($original);
            } else {
                $context->clear();
            }
        }
    }

    public static function seedForActiveCompany(): void
    {
        // Level 1: Root Account Classes (1000 - 6000)
        $roots = [
            '1000' => ['Assets', AccountClass::ASSET, NormalBalance::DEBIT],
            '2000' => ['Liabilities', AccountClass::LIABILITY, NormalBalance::CREDIT],
            '3000' => ['Equity', AccountClass::EQUITY, NormalBalance::CREDIT],
            '4000' => ['Revenue', AccountClass::REVENUE, NormalBalance::CREDIT],
            '5000' => ['Cost of Goods Sold', AccountClass::COGS, NormalBalance::DEBIT],
            '6000' => ['Operating Expenses', AccountClass::EXPENSE, NormalBalance::DEBIT],
        ];

        $nodes = [];
        foreach ($roots as $code => [$name, $class, $normal]) {
            $nodes[$code] = self::upsertNode(
                code: $code,
                name: $name,
                class: $class,
                normal: $normal,
                parent: null,
                isPostable: false,
            );
        }

        // Level 2: Account Groups
        $groups = [
            '1010' => ['Cash & Bank Equivalents', '1000', AccountClass::ASSET, NormalBalance::DEBIT],
            '1100' => ['Receivables', '1000', AccountClass::ASSET, NormalBalance::DEBIT],
            '1150' => ['Employee Advances & Loans', '1000', AccountClass::ASSET, NormalBalance::DEBIT],
            '1200' => ['Inventory', '1000', AccountClass::ASSET, NormalBalance::DEBIT],
            '1500' => ['Property, Plant & Equipment', '1000', AccountClass::ASSET, NormalBalance::DEBIT],
            '2010' => ['Trade Payables', '2000', AccountClass::LIABILITY, NormalBalance::CREDIT],
            '2020' => ['Clearing & Accrued Purchases', '2000', AccountClass::LIABILITY, NormalBalance::CREDIT],
            '2030' => ['Tax Liabilities', '2000', AccountClass::LIABILITY, NormalBalance::CREDIT],
            '2040' => ['Payroll Liabilities', '2000', AccountClass::LIABILITY, NormalBalance::CREDIT],
            '3010' => ['Capital & Opening Equity', '3000', AccountClass::EQUITY, NormalBalance::CREDIT],
            '3020' => ['Retained Earnings', '3000', AccountClass::EQUITY, NormalBalance::CREDIT],
            '3900' => ['Migration & Suspense Accounts', '3000', AccountClass::EQUITY, NormalBalance::CREDIT],
            '4010' => ['Product Sales Revenue', '4000', AccountClass::REVENUE, NormalBalance::CREDIT],
            '4090' => ['Contra Revenue & Discounts', '4000', AccountClass::REVENUE, NormalBalance::DEBIT],
            '4100' => ['Other Income & Asset Disposal Gains', '4000', AccountClass::REVENUE, NormalBalance::CREDIT],
            '5010' => ['Direct Cost of Sales', '5000', AccountClass::COGS, NormalBalance::DEBIT],
            '5100' => ['Procurement Variances', '5000', AccountClass::COGS, NormalBalance::DEBIT],
            '5200' => ['Inventory Adjustments', '5000', AccountClass::COGS, NormalBalance::DEBIT],
            '6010' => ['Payroll & Staff Costs', '6000', AccountClass::EXPENSE, NormalBalance::DEBIT],
            '6020' => ['General & Administrative Expenses', '6000', AccountClass::EXPENSE, NormalBalance::DEBIT],
            '6030' => ['Depreciation & Asset Losses', '6000', AccountClass::EXPENSE, NormalBalance::DEBIT],
        ];

        foreach ($groups as $code => [$name, $parentCode, $class, $normal]) {
            $nodes[$code] = self::upsertNode(
                code: $code,
                name: $name,
                class: $class,
                normal: $normal,
                parent: $nodes[$parentCode],
                isPostable: false,
            );
        }

        // Level 3: Postable Leaf Accounts (Segmented codes + Control & Sub-Ledger Rules)
        $leaves = [
            // Assets
            ['1010-01-001', 'Cash on Hand', '1010', AccountClass::ASSET, NormalBalance::DEBIT, false, null, SystemAccountTag::CASH_MAIN, '1010'],
            ['1010-02-001', 'Main Operating Bank', '1010', AccountClass::ASSET, NormalBalance::DEBIT, false, null, SystemAccountTag::BANK_MAIN, '1020'],
            ['1010-03-001', 'Card & Merchant Clearing', '1010', AccountClass::ASSET, NormalBalance::DEBIT, false, null, SystemAccountTag::CARD_CLEARING, '1030'],
            ['1010-04-001', 'Other Payment Clearing', '1010', AccountClass::ASSET, NormalBalance::DEBIT, false, null, SystemAccountTag::OTHER_CLEARING, '1040'],
            ['1100-01-001', 'Accounts Receivable Control', '1100', AccountClass::ASSET, NormalBalance::DEBIT, true, SubledgerType::CUSTOMER, SystemAccountTag::AR_CONTROL, '1100'],
            ['1150-01-001', 'Employee Advances & Loans Receivable', '1150', AccountClass::ASSET, NormalBalance::DEBIT, true, SubledgerType::EMPLOYEE, SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, '1150'],
            ['1200-01-001', 'Inventory Asset', '1200', AccountClass::ASSET, NormalBalance::DEBIT, true, null, SystemAccountTag::INVENTORY_ASSET, '1200'],
            ['1500-01-001', 'Fixed Assets Cost (PP&E)', '1500', AccountClass::ASSET, NormalBalance::DEBIT, false, null, SystemAccountTag::FIXED_ASSET_COST, '1500'],
            ['1500-02-001', 'Accumulated Depreciation (Contra-Asset)', '1500', AccountClass::ASSET, NormalBalance::CREDIT, false, null, SystemAccountTag::ACCUMULATED_DEPRECIATION, '1510'],

            // Liabilities
            ['2010-01-001', 'Accounts Payable Control', '2010', AccountClass::LIABILITY, NormalBalance::CREDIT, true, SubledgerType::VENDOR, SystemAccountTag::AP_CONTROL, '2010'],
            ['2020-01-001', 'GRNI Clearing (Purchases Need Supervision)', '2020', AccountClass::LIABILITY, NormalBalance::CREDIT, true, SubledgerType::VENDOR, SystemAccountTag::GRNI_CLEARING, '2020'],
            ['2030-01-001', 'Sales Tax / VAT Payable', '2030', AccountClass::LIABILITY, NormalBalance::CREDIT, false, null, SystemAccountTag::TAX_PAYABLE, '2030'],
            ['2040-01-001', 'Net Salary Payable', '2040', AccountClass::LIABILITY, NormalBalance::CREDIT, true, SubledgerType::EMPLOYEE, SystemAccountTag::NET_SALARY_PAYABLE, '2040'],

            // Equity
            ['3010-01-001', 'Opening Balance Equity', '3010', AccountClass::EQUITY, NormalBalance::CREDIT, false, null, SystemAccountTag::OPENING_EQUITY, '3010'],
            ['3020-01-001', 'Retained Earnings', '3020', AccountClass::EQUITY, NormalBalance::CREDIT, false, null, SystemAccountTag::RETAINED_EARNINGS, '3020'],
            ['3900-01-001', 'Legacy Migration Suspense', '3900', AccountClass::EQUITY, NormalBalance::CREDIT, false, null, SystemAccountTag::MIGRATION_SUSPENSE, '3900'],

            // Revenue
            ['4010-01-001', 'Sales Revenue', '4010', AccountClass::REVENUE, NormalBalance::CREDIT, false, null, SystemAccountTag::SALES_REVENUE, '4010'],
            ['4090-01-001', 'Sales Discounts', '4090', AccountClass::REVENUE, NormalBalance::DEBIT, false, null, SystemAccountTag::SALES_DISCOUNT, '4090'],
            ['4100-01-001', 'Gain on Disposal of Fixed Assets', '4100', AccountClass::REVENUE, NormalBalance::CREDIT, false, null, SystemAccountTag::ASSET_DISPOSAL_GAIN, '4100'],

            // COGS & Variances
            ['5010-01-001', 'Cost of Goods Sold', '5010', AccountClass::COGS, NormalBalance::DEBIT, false, null, SystemAccountTag::COGS_EXPENSE, '5010'],
            ['5100-01-001', 'Purchase Price Variance (PPV)', '5100', AccountClass::COGS, NormalBalance::DEBIT, false, null, SystemAccountTag::PURCHASE_PRICE_VARIANCE, '5100'],
            ['5200-01-001', 'Inventory Adjustment & Shrinkage', '5200', AccountClass::COGS, NormalBalance::DEBIT, false, null, SystemAccountTag::INVENTORY_ADJUSTMENT, '5200'],

            // Operating Expenses
            ['6010-01-001', 'Salaries & Wages Expense', '6010', AccountClass::EXPENSE, NormalBalance::DEBIT, false, null, SystemAccountTag::SALARIES_EXPENSE, '6010'],
            ['6020-01-001', 'General Operating Expenses', '6020', AccountClass::EXPENSE, NormalBalance::DEBIT, false, null, SystemAccountTag::OPERATING_EXPENSE_DEFAULT, '6020'],
            ['6030-01-001', 'Depreciation Expense', '6030', AccountClass::EXPENSE, NormalBalance::DEBIT, false, null, SystemAccountTag::DEPRECIATION_EXPENSE, '6030'],
            ['6030-02-001', 'Loss on Disposal of Fixed Assets', '6030', AccountClass::EXPENSE, NormalBalance::DEBIT, false, null, SystemAccountTag::ASSET_DISPOSAL_LOSS, '6035'],
        ];

        foreach ($leaves as [$code, $name, $parentCode, $class, $normal, $isControl, $subledger, $tag, $legacyCode]) {
            self::upsertNode(
                code: $code,
                name: $name,
                class: $class,
                normal: $normal,
                parent: $nodes[$parentCode],
                isPostable: true,
                isControl: $isControl,
                subledger: $subledger,
                tag: $tag,
                legacyCode: $legacyCode,
            );
        }
    }

    private static function upsertNode(
        string $code,
        string $name,
        AccountClass $class,
        NormalBalance $normal,
        ?ChartOfAccount $parent,
        bool $isPostable,
        bool $isControl = false,
        ?SubledgerType $subledger = null,
        ?SystemAccountTag $tag = null,
        ?string $legacyCode = null,
    ): ChartOfAccount {
        $level = $parent ? $parent->level + 1 : 1;

        $account = ChartOfAccount::firstOrCreate(
            ['account_code' => $code],
            [
                'parent_id' => $parent?->id,
                'name' => $name,
                'account_class' => $class,
                'normal_balance' => $normal,
                'level' => $level,
                'path' => '/',
                'is_postable' => $isPostable,
                'is_control_account' => $isControl,
                'required_subledger_type' => $subledger,
                'system_tag' => $tag?->value,
                'legacy_account_code' => $legacyCode,
                'is_active' => true,
            ]
        );

        $expectedPath = ($parent ? rtrim($parent->path, '/') : '').'/'.$account->id.'/';
        if ($account->path !== $expectedPath) {
            $account->update(['path' => $expectedPath]);
        }

        return $account;
    }
}
