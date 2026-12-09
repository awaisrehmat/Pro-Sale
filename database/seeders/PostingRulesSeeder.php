<?php

namespace Database\Seeders;

use App\Domain\Accounting\Enums\{EntryType, SubledgerType, SystemAccountTag};
use App\Models\{Company, PostingRule, PostingRuleLine};
use App\Tenancy\CompanyContext;
use Illuminate\Database\Seeder;

class PostingRulesSeeder extends Seeder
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
        $rules = [
            [
                'rule_code' => 'PROC_GOODS_RECEIPT',
                'event_type' => 'GOODS_RECEIPT_POSTED',
                'name' => 'Goods Receipt (GRN)',
                'description' => 'DR Inventory Asset / CR GRNI Clearing upon ReceivingOrder posting.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::INVENTORY_ASSET->value, 'inventory_cost', null, null, false, 'Goods received into inventory'],
                    [2, EntryType::CREDIT, SystemAccountTag::GRNI_CLEARING->value, 'inventory_cost', SubledgerType::VENDOR->value, 'supplier_id', false, 'GRNI accrual pending vendor invoice'],
                ],
            ],
            [
                'rule_code' => 'PROC_VENDOR_INVOICE',
                'event_type' => 'VENDOR_INVOICE_POSTED',
                'name' => 'Vendor Invoice 3-Way Match',
                'description' => 'Clears GRNI against AP Control and routes PO-to-Invoice price variance to PPV.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::GRNI_CLEARING->value, 'grni_matched', SubledgerType::VENDOR->value, 'supplier_id', false, 'Clear GRNI for matched receipt'],
                    [2, EntryType::DEBIT, SystemAccountTag::PURCHASE_PRICE_VARIANCE->value, 'variance_debit', null, null, true, 'Unfavorable purchase price variance'],
                    [3, EntryType::CREDIT, SystemAccountTag::PURCHASE_PRICE_VARIANCE->value, 'variance_credit', null, null, true, 'Favorable purchase price variance'],
                    [4, EntryType::DEBIT, SystemAccountTag::TAX_PAYABLE->value, 'tax_amount', null, null, true, 'Input tax credit'],
                    [5, EntryType::CREDIT, SystemAccountTag::AP_CONTROL->value, 'invoice_total', SubledgerType::VENDOR->value, 'supplier_id', false, 'Vendor payable recognized'],
                ],
            ],
            [
                'rule_code' => 'PROC_DIRECT_PURCHASE',
                'event_type' => 'DIRECT_PURCHASE_POSTED',
                'name' => 'Direct Purchase Posting',
                'description' => 'Direct purchase bill posting DR Inventory / CR AP Control.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::INVENTORY_ASSET->value, 'grand_total', null, null, false, 'Direct purchase inventory receipt'],
                    [2, EntryType::CREDIT, SystemAccountTag::AP_CONTROL->value, 'grand_total', SubledgerType::VENDOR->value, 'supplier_id', false, 'Supplier payable'],
                ],
            ],
            [
                'rule_code' => 'PROC_VENDOR_PAYMENT',
                'event_type' => 'VENDOR_PAYMENT_POSTED',
                'name' => 'Vendor Payment Voucher',
                'description' => 'DR AP Control / CR Cash or Bank.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::AP_CONTROL->value, 'amount', SubledgerType::VENDOR->value, 'supplier_id', false, 'Vendor payable settlement'],
                    [2, EntryType::CREDIT, '{payment_account_tag}', 'amount', null, null, false, 'Cash/Bank disbursement'],
                ],
            ],
            [
                'rule_code' => 'SALES_INVOICE_POST',
                'event_type' => 'SALE_INVOICE_POSTED',
                'name' => 'Sales Invoice & COGS',
                'description' => 'DR AR Control (+ Sales Discount) / CR Sales Revenue + Tax Payable, and DR COGS / CR Inventory Asset.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::AR_CONTROL->value, 'grand_total', SubledgerType::CUSTOMER->value, 'customer_id', false, 'Customer receivable'],
                    [2, EntryType::DEBIT, SystemAccountTag::SALES_DISCOUNT->value, 'discount', null, null, true, 'Invoice sales discount'],
                    [3, EntryType::CREDIT, SystemAccountTag::SALES_REVENUE->value, 'subtotal', null, null, false, 'Gross sales revenue'],
                    [4, EntryType::CREDIT, SystemAccountTag::TAX_PAYABLE->value, 'tax', null, null, true, 'Output sales tax payable'],
                    [5, EntryType::DEBIT, SystemAccountTag::COGS_EXPENSE->value, 'cogs', null, null, true, 'Cost of goods sold'],
                    [6, EntryType::CREDIT, SystemAccountTag::INVENTORY_ASSET->value, 'cogs', null, null, true, 'Inventory reduction for sale'],
                ],
            ],
            [
                'rule_code' => 'SALES_RECEIPT_POST',
                'event_type' => 'CUSTOMER_RECEIPT_POSTED',
                'name' => 'Customer Receipt Voucher',
                'description' => 'DR Cash or Bank / CR AR Control.',
                'lines' => [
                    [1, EntryType::DEBIT, '{payment_account_tag}', 'amount', null, null, false, 'Cash/Bank collection'],
                    [2, EntryType::CREDIT, SystemAccountTag::AR_CONTROL->value, 'amount', SubledgerType::CUSTOMER->value, 'customer_id', false, 'Customer receivable settlement'],
                ],
            ],
            [
                'rule_code' => 'EXPENSE_POST',
                'event_type' => 'EXPENSE_POSTED',
                'name' => 'Operating Expense Posting',
                'description' => 'DR Operating Expense / CR Cash or Bank.',
                'lines' => [
                    [1, EntryType::DEBIT, '{expense_account_tag}', 'amount', null, null, false, 'Operating expense incurred'],
                    [2, EntryType::CREDIT, '{payment_account_tag}', 'amount', null, null, false, 'Expense payment disbursement'],
                ],
            ],
            [
                'rule_code' => 'STOCK_ADJUST_IN',
                'event_type' => 'STOCK_ADJUSTMENT_INCREASE',
                'name' => 'Positive Stock Adjustment',
                'description' => 'DR Inventory Asset / CR Inventory Adjustment.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::INVENTORY_ASSET->value, 'adjustment_value', null, null, false, 'Stock count increase'],
                    [2, EntryType::CREDIT, SystemAccountTag::INVENTORY_ADJUSTMENT->value, 'adjustment_value', null, null, false, 'Inventory adjustment gain'],
                ],
            ],
            [
                'rule_code' => 'STOCK_ADJUST_OUT',
                'event_type' => 'STOCK_ADJUSTMENT_DECREASE',
                'name' => 'Negative Stock Adjustment',
                'description' => 'DR Inventory Adjustment / CR Inventory Asset.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::INVENTORY_ADJUSTMENT->value, 'adjustment_value', null, null, false, 'Stock shrinkage / loss'],
                    [2, EntryType::CREDIT, SystemAccountTag::INVENTORY_ASSET->value, 'adjustment_value', null, null, false, 'Inventory reduction'],
                ],
            ],
            [
                'rule_code' => 'HR_LOAN_DISBURSE',
                'event_type' => 'EMPLOYEE_LOAN_DISBURSED',
                'name' => 'Employee Loan Disbursement',
                'description' => 'DR Employee Loans Receivable / CR Cash or Bank.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE->value, 'principal', SubledgerType::EMPLOYEE->value, 'employee_id', false, 'Employee loan advance disbursed'],
                    [2, EntryType::CREDIT, '{payment_account_tag}', 'principal', null, null, false, 'Loan cash/bank outflow'],
                ],
            ],
            [
                'rule_code' => 'HR_PAYROLL_POST',
                'event_type' => 'PAYROLL_POSTED',
                'name' => 'Payroll Accrual & Loan Deduction',
                'description' => 'DR Salaries Expense / CR Employee Loans Receivable + CR Net Salary Payable.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::SALARIES_EXPENSE->value, 'gross_salary', null, null, false, 'Monthly gross salary expense'],
                    [2, EntryType::CREDIT, SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE->value, 'loan_deduction', SubledgerType::EMPLOYEE->value, 'employee_id', true, 'Payroll loan installment recovery'],
                    [3, EntryType::CREDIT, SystemAccountTag::NET_SALARY_PAYABLE->value, 'net_salary', SubledgerType::EMPLOYEE->value, 'employee_id', false, 'Net salary payable to employee'],
                ],
            ],
            [
                'rule_code' => 'HR_PAYROLL_PAY',
                'event_type' => 'PAYROLL_PAID',
                'name' => 'Payroll Disbursement',
                'description' => 'DR Net Salary Payable / CR Cash or Bank.',
                'lines' => [
                    [1, EntryType::DEBIT, SystemAccountTag::NET_SALARY_PAYABLE->value, 'net_salary', SubledgerType::EMPLOYEE->value, 'employee_id', false, 'Net salary payout'],
                    [2, EntryType::CREDIT, '{payment_account_tag}', 'net_salary', null, null, false, 'Payroll bank/cash disbursement'],
                ],
            ],
        ];

        foreach ($rules as $ruleData) {
            $rule = PostingRule::firstOrCreate(
                ['rule_code' => $ruleData['rule_code']],
                [
                    'event_type' => $ruleData['event_type'],
                    'name' => $ruleData['name'],
                    'description' => $ruleData['description'],
                    'version' => 1,
                    'is_active' => true,
                ]
            );

            foreach ($ruleData['lines'] as [$order, $entryType, $tag, $amountKey, $subledgerType, $subledgerKey, $isOptional, $memo]) {
                PostingRuleLine::firstOrCreate(
                    ['posting_rule_id' => $rule->id, 'line_order' => $order],
                    [
                        'entry_type' => $entryType,
                        'account_system_tag' => $tag,
                        'amount_key' => $amountKey,
                        'subledger_type' => $subledgerType,
                        'subledger_key' => $subledgerKey,
                        'is_optional' => $isOptional,
                        'memo_template' => $memo,
                    ]
                );
            }
        }
    }
}
