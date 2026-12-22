<?php

namespace App\Services;

use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Payment, Product, Sale};
use App\Support\Numbers;
use App\Tenancy\FinancialYearContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(
        private StockService $stock,
        private ?AccountingPostingService $accounting = null,
        private ?PostingRuleEngine $rules = null,
        private ?ChartOfAccountsService $coa = null,
    ) {}

    public function create(array $data, int $userId): Sale
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->coa()->ensureSeededForActiveCompany();

            $subtotal = 0.0;
            foreach ($data['items'] as $index => $item) {
                $gross = round((float) $item['quantity'] * (float) $item['unit_price'], 2);
                $itemDiscount = round((float) ($item['discount'] ?? 0), 2);
                if ($itemDiscount > $gross) {
                    throw ValidationException::withMessages(["items.{$index}.discount" => 'Item discount cannot exceed line gross amount.']);
                }
                $subtotal = round($subtotal + ($gross - $itemDiscount), 2);
            }

            $headerDiscount = round((float) ($data['discount'] ?? 0), 2);
            if ($headerDiscount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'Discount cannot exceed subtotal.']);
            }

            $tax = round((float) ($data['tax'] ?? 0), 2);
            $total = round($subtotal - $headerDiscount + $tax, 2);
            $paid = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paid > $total) {
                throw ValidationException::withMessages(['paid_amount' => 'Paid amount cannot exceed grand total.']);
            }

            $due = round($total - $paid, 2);
            $sale = Sale::create([
                ...Arr::except($data, 'items'),
                'sale_number' => Numbers::next('SI', $data['sale_date']),
                'subtotal' => $subtotal,
                'discount' => $headerDiscount,
                'tax' => $tax,
                'grand_total' => $total,
                'paid_amount' => $paid,
                'due_amount' => $due,
                'payment_status' => $paid <= 0 ? 'unpaid' : ($due > 0 ? 'partial' : 'paid'),
                'status' => 'completed',
                'created_by' => $userId,
            ]);

            $cogsMinor = 0;
            foreach ($data['items'] as $item) {
                $p = Product::query()->lockForUpdate()->where('is_active', true)->findOrFail($item['product_id']);
                $qty = (float) $item['quantity'];
                if ($qty > (float) $p->current_stock) {
                    throw ValidationException::withMessages(['items' => "Only {$p->current_stock} units of {$p->name} are available."]);
                }
                $itemDiscount = round((float) ($item['discount'] ?? 0), 2);
                $line = round($qty * (float) $item['unit_price'] - $itemDiscount, 2);
                $sale->items()->create([
                    'product_id' => $p->id,
                    'quantity' => $qty,
                    'unit_price' => $item['unit_price'],
                    'discount' => $itemDiscount,
                    'line_total' => $line,
                    'unit_cost' => $p->average_cost,
                ]);
                $cogsMinor += Money::multiplyQuantityByUnitMinor($qty, Money::fromDecimal((float) $p->average_cost)->minor)->minor;
                $this->stock->move($p, 0, $qty, 'sale', $sale, $sale->sale_number, (float) $p->average_cost, $userId, null, $data['sale_date']);
            }

            // Double-entry GL posting: DR AR Control (+ Sales Discount) / CR Sales Revenue + Tax Payable, and DR COGS / CR Inventory Asset
            $subtotalMinor = Money::fromDecimal($subtotal)->minor;
            $discountMinor = Money::fromDecimal($headerDiscount)->minor;
            $taxMinor = Money::fromDecimal($tax)->minor;
            $grandTotalMinor = Money::fromDecimal($total)->minor;

            if ($grandTotalMinor > 0 || $cogsMinor > 0) {
                $tx = $this->accounting()->post(
                    $this->rules()->buildFromRule(
                        ruleCode: 'SALES_INVOICE_POST',
                        amounts: [
                            'grand_total' => $grandTotalMinor,
                            'discount' => $discountMinor,
                            'subtotal' => $subtotalMinor,
                            'tax' => $taxMinor,
                            'cogs' => $cogsMinor,
                        ],
                        context: [
                            'customer_id' => $sale->customer_id,
                            'source_document_type' => 'sale',
                            'source_document_id' => $sale->id,
                            'description' => "Sales invoice {$sale->sale_number}",
                            'audit_snapshot' => [
                                'sale_number' => $sale->sale_number,
                                'customer_id' => $sale->customer_id,
                                'grand_total_minor' => $grandTotalMinor,
                                'cogs_minor' => $cogsMinor,
                            ],
                        ],
                        postingDate: $data['sale_date'],
                        idempotencyKey: "sale:{$sale->id}:v1",
                        createdBy: $userId,
                    )
                );
                $sale->update(['gl_transaction_id' => $tx->id]);
            }

            if ($paid > 0) {
                $payment = Payment::create([
                    'payment_number' => Numbers::next('RV', $data['sale_date']),
                    'payment_date' => $data['sale_date'],
                    'payment_type' => 'customer_payment',
                    'customer_id' => $sale->customer_id,
                    'sale_id' => $sale->id,
                    'amount' => $paid,
                    'payment_method' => $data['payment_method'],
                    'created_by' => $userId,
                ]);

                $paidMinor = Money::fromDecimal($paid)->minor;
                $payTx = $this->accounting()->post(
                    $this->rules()->buildFromRule(
                        ruleCode: 'SALES_RECEIPT_POST',
                        amounts: ['amount' => $paidMinor],
                        context: [
                            'customer_id' => $sale->customer_id,
                            'payment_method' => $data['payment_method'],
                            'source_document_type' => 'payment',
                            'source_document_id' => $payment->id,
                            'description' => "Customer receipt {$payment->payment_number} for {$sale->sale_number}",
                            'audit_snapshot' => [
                                'payment_number' => $payment->payment_number,
                                'sale_id' => $sale->id,
                                'amount_minor' => $paidMinor,
                            ],
                        ],
                        postingDate: $data['sale_date'],
                        idempotencyKey: "payment:{$payment->id}:v1",
                        createdBy: $userId,
                    )
                );
                $payment->update(['gl_transaction_id' => $payTx->id]);
            }

            return $sale->load('customer', 'items.product', 'payments');
        });
    }

    public function cancel(Sale $sale, int $userId): Sale
    {
        return DB::transaction(function () use ($sale, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $sale = Sale::query()->with('items', 'payments')->lockForUpdate()->findOrFail($sale->id);
            if ($sale->financial_year_id !== app(FinancialYearContext::class)->requireId()) {
                throw ValidationException::withMessages(['status' => 'A sale from a closed fiscal year cannot be cancelled.']);
            }
            if ($sale->status === 'cancelled') {
                throw ValidationException::withMessages(['status' => 'Sale is already cancelled.']);
            }
            if ((float) ($sale->returned_amount ?? 0) > 0) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot cancel a sale that already has posted sales returns. Reverse linked credit notes first.',
                ]);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $movementDate = $today < $start ? $start : ($today > $end ? $end : $today);

            foreach ($sale->items as $item) {
                $p = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                $this->stock->move($p, (float) $item->quantity, 0, 'sale_cancellation', $sale, $sale->sale_number, (float) $item->unit_cost, $userId, null, $movementDate);
            }

            foreach ($sale->payments as $payment) {
                if (! $payment->is_reversed && $payment->gl_transaction_id) {
                    $this->accounting()->reverseTransaction($payment->gl_transaction_id, "Sale {$sale->sale_number} cancelled", $userId, $movementDate);
                }
            }

            if ($sale->gl_transaction_id) {
                $this->accounting()->reverseTransaction($sale->gl_transaction_id, "Sale {$sale->sale_number} cancelled", $userId, $movementDate);
            }

            $sale->payments()->update(['is_reversed' => true]);
            $sale->update(['status' => 'cancelled']);

            // Revert linked SalesOrder invoiced quantities & status so the order is not deadlocked
            if ($sale->sales_order_id) {
                $order = \App\Models\SalesOrder::query()->with('items')->lockForUpdate()->find($sale->sales_order_id);
                if ($order && $order->status !== 'CANCELLED') {
                    foreach ($sale->items as $saleItem) {
                        $remainingToRevert = (float) $saleItem->quantity;
                        foreach ($order->items->where('product_id', $saleItem->product_id) as $soItem) {
                            if ($remainingToRevert <= 0) {
                                break;
                            }
                            $currInv = (float) $soItem->invoiced_qty;
                            if ($currInv <= 0) {
                                continue;
                            }
                            $dec = min($currInv, $remainingToRevert);
                            $soItem->update(['invoiced_qty' => max(0, round($currInv - $dec, 3))]);
                            $remainingToRevert = round($remainingToRevert - $dec, 3);
                        }
                    }
                    $order->load('items');
                    $anyInvoiced = $order->items->contains(fn ($i) => (float) $i->invoiced_qty > 0);
                    $allInvoiced = $order->items->every(fn ($i) => (float) $i->invoiced_qty >= (float) $i->ordered_qty);
                    $order->update([
                        'status' => $allInvoiced ? 'INVOICED' : ($anyInvoiced ? 'PARTIALLY_INVOICED' : 'CONFIRMED'),
                    ]);
                }
            }

            return $sale->fresh(['customer', 'items.product', 'payments']);
        });
    }

    private function accounting(): AccountingPostingService
    {
        return $this->accounting ??= app(AccountingPostingService::class);
    }

    private function rules(): PostingRuleEngine
    {
        return $this->rules ??= app(PostingRuleEngine::class);
    }

    private function coa(): ChartOfAccountsService
    {
        return $this->coa ??= app(ChartOfAccountsService::class);
    }
}
