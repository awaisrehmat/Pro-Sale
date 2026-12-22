<?php

namespace App\Services;

use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Customer, Payment, Purchase, Sale, Supplier};
use App\Support\Numbers;
use App\Tenancy\FinancialYearContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function record(array $data, int $userId): Payment
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            app(ChartOfAccountsService::class)->ensureSeededForActiveCompany();

            $amount = round((float) $data['amount'], 2);
            $document = null;
            $year = app(FinancialYearContext::class)->financialYear();
            $financialYears = app(FinancialYearService::class);

            if ($data['payment_type'] === 'supplier_payment') {
                $party = Supplier::query()->lockForUpdate()->findOrFail($data['supplier_id']);
                $viDue = round(((int) \App\Models\VendorInvoice::where('financial_year_id', $year->id)
                    ->where('supplier_id', $party->id)
                    ->where('status', 'POSTED')
                    ->sum('due_minor')) / 100, 2);
                $projectAp = round(((int) \App\Models\ProjectEntry::where('financial_year_id', $year->id)
                    ->where('supplier_id', $party->id)
                    ->where('status', 'POSTED')
                    ->where('payment_method', 'ap_credit')
                    ->sum('amount_minor')) / 100, 2);
                $faAp = round(((int) \App\Models\FixedAsset::where('supplier_id', $party->id)
                    ->where('funding_source', 'vendor_credit')
                    ->whereDate('acquisition_date', '>=', $year->start_date)
                    ->whereDate('acquisition_date', '<=', $year->end_date)
                    ->sum('acquisition_cost_minor')) / 100, 2);

                $partyOutstanding = round(
                    $financialYears->partyOpening($year, 'supplier', $party->id, (float) $party->opening_balance)
                    + (float) $party->purchases()->where('financial_year_id', $year->id)->where('status', 'completed')->sum('grand_total')
                    + $viDue + $projectAp + $faAp
                    - (float) $party->payments()->where('financial_year_id', $year->id)->where('payment_type', 'supplier_payment')->where('is_reversed', false)->sum('amount'),
                    2
                );
                if (! empty($data['purchase_id'])) {
                    $document = Purchase::query()->lockForUpdate()->where('financial_year_id', $year->id)->where('supplier_id', $party->id)->where('status', 'completed')->findOrFail($data['purchase_id']);
                    $outstanding = round(min((float) $document->due_amount, $partyOutstanding), 2);
                } else {
                    $outstanding = $partyOutstanding;
                }
            } else {
                $party = Customer::query()->lockForUpdate()->findOrFail($data['customer_id']);
                $arCredits = round(((int) \App\Models\SalesReturn::where('financial_year_id', $year->id)
                    ->where('customer_id', $party->id)
                    ->where('status', 'POSTED')
                    ->where('refund_mode', 'AR_CREDIT')
                    ->sum('total_credit_minor')) / 100, 2);
                $projectAr = round(((int) \App\Models\ProjectEntry::where('financial_year_id', $year->id)
                    ->where('status', 'POSTED')
                    ->where('entry_type', 'REVENUE')
                    ->where('payment_method', 'ar_invoice')
                    ->whereHas('project', fn ($q) => $q->where('customer_id', $party->id))
                    ->sum('amount_minor')) / 100, 2);

                $partyOutstanding = round(
                    $financialYears->partyOpening($year, 'customer', $party->id, (float) $party->opening_balance)
                    + (float) $party->sales()->where('financial_year_id', $year->id)->where('status', 'completed')->sum('grand_total')
                    + $projectAr
                    - $arCredits
                    - (float) $party->payments()->where('financial_year_id', $year->id)->where('payment_type', 'customer_payment')->where('is_reversed', false)->sum('amount'),
                    2
                );
                if (! empty($data['sale_id'])) {
                    $document = Sale::query()->lockForUpdate()->where('financial_year_id', $year->id)->where('customer_id', $party->id)->where('status', 'completed')->findOrFail($data['sale_id']);
                    $outstanding = round(min((float) $document->due_amount, $partyOutstanding), 2);
                } else {
                    $outstanding = $partyOutstanding;
                }
            }

            if ($amount > $outstanding) {
                throw ValidationException::withMessages(['amount' => "Payment cannot exceed outstanding amount of {$outstanding}."]);
            }

            $payment = Payment::create([
                ...$data,
                'amount' => $amount,
                'payment_number' => Numbers::next($data['payment_type'] === 'supplier_payment' ? 'PV' : 'RV', $data['payment_date']),
                'created_by' => $userId,
            ]);

            if ($document) {
                $paid = round((float) $document->paid_amount + $amount, 2);
                $arReturnCredit = $document instanceof Sale
                    ? round(((int) \App\Models\SalesReturn::where('sale_id', $document->id)->where('status', 'POSTED')->where('refund_mode', 'AR_CREDIT')->sum('total_credit_minor')) / 100, 2)
                    : 0.0;
                $due = max(0, round((float) $document->grand_total - $arReturnCredit - $paid, 2));
                $document->update([
                    'paid_amount' => $paid,
                    'due_amount' => $due,
                    'payment_status' => $due <= 0 ? 'paid' : 'partial',
                ]);
            }

            $isSupplier = $data['payment_type'] === 'supplier_payment';
            $amountMinor = Money::fromDecimal($amount)->minor;
            $tx = app(AccountingPostingService::class)->post(
                app(PostingRuleEngine::class)->buildFromRule(
                    ruleCode: $isSupplier ? 'PROC_VENDOR_PAYMENT' : 'SALES_RECEIPT_POST',
                    amounts: ['amount' => $amountMinor],
                    context: [
                        'supplier_id' => $payment->supplier_id,
                        'customer_id' => $payment->customer_id,
                        'payment_method' => $payment->payment_method,
                        'source_document_type' => 'payment',
                        'source_document_id' => $payment->id,
                        'description' => ($isSupplier ? 'Payment voucher ' : 'Receipt voucher ').$payment->payment_number,
                        'audit_snapshot' => [
                            'payment_number' => $payment->payment_number,
                            'payment_type' => $payment->payment_type,
                            'amount_minor' => $amountMinor,
                        ],
                    ],
                    postingDate: $data['payment_date'],
                    idempotencyKey: "payment:{$payment->id}:v1",
                    createdBy: $userId,
                )
            );
            $payment->update(['gl_transaction_id' => $tx->id]);

            return $payment->load('supplier', 'customer', 'purchase', 'sale');
        });
    }
}
