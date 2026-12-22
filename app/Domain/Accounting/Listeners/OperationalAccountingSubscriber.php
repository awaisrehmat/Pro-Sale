<?php

namespace App\Domain\Accounting\Listeners;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Events\{
    EmployeeLoanDisbursed,
    GoodsReceiptPosted,
    PayrollPaid,
    PayrollPosted,
    VendorInvoiceVerified,
};
use App\Domain\Accounting\Services\{AccountingPostingService, PostingRuleEngine};
use Illuminate\Events\Dispatcher;

/**
 * Synchronous in-transaction event subscriber routing operational domain events
 * into the centralized AccountingPostingService. Never queued: GL failures must
 * roll back the triggering operational state change atomically.
 */
class OperationalAccountingSubscriber
{
    public function __construct(
        private readonly PostingRuleEngine $rules,
        private readonly AccountingPostingService $postingService,
    ) {}

    public function handleGoodsReceiptPosted(GoodsReceiptPosted $event): void
    {
        $grn = $event->receivingOrder;

        $builder = $this->rules->buildFromRule(
            ruleCode: 'PROC_GOODS_RECEIPT',
            amounts: [
                'inventory_cost' => $grn->total_cost_minor,
            ],
            context: [
                'supplier_id' => $grn->supplier_id,
                'source_document_type' => 'receiving_order',
                'source_document_id' => $grn->id,
                'description' => "Goods receipt {$grn->grn_number} against PO #{$grn->purchase_order_id}",
                'audit_snapshot' => [
                    'grn_number' => $grn->grn_number,
                    'purchase_order_id' => $grn->purchase_order_id,
                    'supplier_id' => $grn->supplier_id,
                    'total_cost_minor' => $grn->total_cost_minor,
                ],
            ],
            postingDate: $grn->received_date->toDateString(),
            idempotencyKey: "receiving_order:{$grn->id}:v1",
            createdBy: $event->actorId,
        );

        $tx = $this->postingService->post($builder);
        $grn->update(['gl_transaction_id' => $tx->id]);
    }

    public function handleVendorInvoiceVerified(VendorInvoiceVerified $event): void
    {
        $invoice = $event->vendorInvoice;
        $varianceDebit = $invoice->variance_minor > 0 ? $invoice->variance_minor : 0;
        $varianceCredit = $invoice->variance_minor < 0 ? abs($invoice->variance_minor) : 0;

        $builder = $this->rules->buildFromRule(
            ruleCode: 'PROC_VENDOR_INVOICE',
            amounts: [
                'grni_matched' => $invoice->grni_matched_minor,
                'variance_debit' => $varianceDebit,
                'variance_credit' => $varianceCredit,
                'tax_amount' => $invoice->tax_minor,
                'invoice_total' => $invoice->grand_total_minor,
            ],
            context: [
                'supplier_id' => $invoice->supplier_id,
                'approved_by' => $invoice->approved_by,
                'source_document_type' => 'vendor_invoice',
                'source_document_id' => $invoice->id,
                'description' => "Vendor invoice {$invoice->document_number} ({$invoice->supplier_invoice_number})",
                'audit_snapshot' => [
                    'document_number' => $invoice->document_number,
                    'supplier_invoice_number' => $invoice->supplier_invoice_number,
                    'receiving_order_id' => $invoice->receiving_order_id,
                    'grni_matched_minor' => $invoice->grni_matched_minor,
                    'variance_minor' => $invoice->variance_minor,
                    'tax_minor' => $invoice->tax_minor,
                    'grand_total_minor' => $invoice->grand_total_minor,
                ],
            ],
            postingDate: $invoice->invoice_date->toDateString(),
            idempotencyKey: "vendor_invoice:{$invoice->id}:v1",
            createdBy: $event->actorId,
        );

        $tx = $this->postingService->post($builder);
        $invoice->update(['gl_transaction_id' => $tx->id]);
    }

    public function handleEmployeeLoanDisbursed(EmployeeLoanDisbursed $event): void
    {
        $loan = $event->loan;

        $label = $loan->loan_type === 'SALARY_ADVANCE' ? 'Employee salary advance' : 'Employee loan';

        $builder = $this->rules->buildFromRule(
            ruleCode: 'HR_LOAN_DISBURSE',
            amounts: [
                'principal' => $loan->principal_minor,
            ],
            context: [
                'employee_id' => $loan->employee_id,
                'payment_method' => $loan->payment_method,
                'source_document_type' => 'employee_loan',
                'source_document_id' => $loan->id,
                'description' => "{$label} {$loan->loan_number} disbursed",
                'audit_snapshot' => [
                    'loan_number' => $loan->loan_number,
                    'loan_type' => $loan->loan_type ?? 'LOAN',
                    'repayment_mode' => $loan->repayment_mode ?? 'SALARY',
                    'employee_id' => $loan->employee_id,
                    'principal_minor' => $loan->principal_minor,
                    'installment_minor' => $loan->installment_minor,
                ],
            ],
            postingDate: $loan->disbursed_date->toDateString(),
            idempotencyKey: "employee_loan:{$loan->id}:v1",
            createdBy: $event->actorId,
        );

        $tx = $this->postingService->post($builder);
        $loan->update(['gl_transaction_id' => $tx->id]);
    }

    public function handlePayrollPosted(PayrollPosted $event): void
    {
        $run = $event->payrollRun->loadMissing('items');

        $builder = JournalEntryBuilder::forEvent(
            eventType: 'PAYROLL_POSTED',
            postingDate: $run->posting_date->toDateString(),
            idempotencyKey: "payroll_run:{$run->id}:post:v1",
            createdBy: $event->actorId,
        )
            ->channel(PostingChannel::SYSTEM)
            ->source('payroll_run', $run->id)
            ->description("Payroll run {$run->run_number} ({$run->period_year}-".str_pad((string) $run->period_month, 2, '0', STR_PAD_LEFT).')')
            ->auditSnapshot([
                'run_number' => $run->run_number,
                'period' => sprintf('%04d-%02d', $run->period_year, $run->period_month),
                'total_gross_minor' => $run->total_gross_minor,
                'total_loan_deduction_minor' => $run->total_loan_deduction_minor,
                'total_net_payable_minor' => $run->total_net_payable_minor,
                'employee_count' => $run->items->count(),
            ]);

        $builder->debit(
            SystemAccountTag::SALARIES_EXPENSE,
            $run->total_gross_minor,
            null,
            null,
            "Gross salaries for {$run->run_number}",
        );

        $totalStatutoryAndOther = 0;
        foreach ($run->items as $item) {
            if ($item->loan_deduction_minor > 0) {
                $builder->credit(
                    SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE,
                    $item->loan_deduction_minor,
                    SubledgerType::EMPLOYEE,
                    $item->employee_id,
                    "Loan installment deduction ({$run->run_number})",
                );
            }
            $totalStatutoryAndOther += (int) $item->tax_deduction_minor
                + (int) $item->eobi_deduction_minor
                + (int) $item->pf_employee_minor
                + (int) $item->other_deductions_minor;

            if ($item->net_salary_minor > 0) {
                $builder->credit(
                    SystemAccountTag::NET_SALARY_PAYABLE,
                    $item->net_salary_minor,
                    SubledgerType::EMPLOYEE,
                    $item->employee_id,
                    "Net salary payable ({$run->run_number})",
                );
            }
        }

        if ($totalStatutoryAndOther > 0) {
            $builder->credit(
                SystemAccountTag::TAX_PAYABLE,
                $totalStatutoryAndOther,
                null,
                null,
                "Payroll income tax, EOBI, PF & statutory withholdings ({$run->run_number})",
            );
        }

        $tx = $this->postingService->post($builder);
        $run->update(['gl_transaction_id' => $tx->id]);
    }

    public function handlePayrollPaid(PayrollPaid $event): void
    {
        $run = $event->payrollRun->loadMissing('items');
        $paymentTag = SystemAccountTag::forPaymentMethod($event->paymentMethod);

        $payableItems = $run->items->filter(fn ($i) => $i->payout_status === 'PENDING' && $i->net_salary_minor > 0);
        $disburseMinor = (int) $payableItems->sum('net_salary_minor');
        if ($disburseMinor <= 0) {
            return;
        }

        $builder = JournalEntryBuilder::forEvent(
            eventType: 'PAYROLL_PAID',
            postingDate: $event->paymentDate,
            idempotencyKey: "payroll_run:{$run->id}:pay:v1",
            createdBy: $event->actorId,
        )
            ->channel(PostingChannel::SYSTEM)
            ->source('payroll_run', $run->id)
            ->description("Payroll disbursement for {$run->run_number}")
            ->auditSnapshot([
                'run_number' => $run->run_number,
                'payment_method' => $event->paymentMethod,
                'disbursed_minor' => $disburseMinor,
            ]);

        foreach ($payableItems as $item) {
            $builder->debit(
                SystemAccountTag::NET_SALARY_PAYABLE,
                $item->net_salary_minor,
                SubledgerType::EMPLOYEE,
                $item->employee_id,
                "Salary payout ({$run->run_number})",
            );
        }

        $builder->credit(
            $paymentTag,
            $disburseMinor,
            null,
            null,
            "Payroll bank/cash payout ({$run->run_number})",
        );

        $tx = $this->postingService->post($builder);
        $run->update(['payment_gl_transaction_id' => $tx->id]);
    }

    public function subscribe(Dispatcher $events): array
    {
        return [
            GoodsReceiptPosted::class => 'handleGoodsReceiptPosted',
            VendorInvoiceVerified::class => 'handleVendorInvoiceVerified',
            EmployeeLoanDisbursed::class => 'handleEmployeeLoanDisbursed',
            PayrollPosted::class => 'handlePayrollPosted',
            PayrollPaid::class => 'handlePayrollPaid',
        ];
    }
}
