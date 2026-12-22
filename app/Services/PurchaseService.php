<?php

namespace App\Services;

use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Payment, Product, Purchase};
use App\Support\Numbers;
use App\Tenancy\FinancialYearContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseService
{
    public function __construct(
        private StockService $stock,
        private ?AccountingPostingService $accounting = null,
        private ?PostingRuleEngine $rules = null,
        private ?ChartOfAccountsService $coa = null,
    ) {}

    public function create(array $data, int $userId): Purchase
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

            $additionalCost = round((float) ($data['additional_cost'] ?? 0), 2);
            $total = round($subtotal - $headerDiscount + $additionalCost, 2);
            $paid = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paid > $total) {
                throw ValidationException::withMessages(['paid_amount' => 'Paid amount cannot exceed grand total.']);
            }

            $due = round($total - $paid, 2);
            $purchase = Purchase::create([
                ...Arr::except($data, 'items'),
                'purchase_number' => Numbers::next('PO', $data['purchase_date']),
                'subtotal' => $subtotal,
                'discount' => $headerDiscount,
                'additional_cost' => $additionalCost,
                'grand_total' => $total,
                'paid_amount' => $paid,
                'due_amount' => $due,
                'payment_status' => $paid <= 0 ? 'unpaid' : ($due > 0 ? 'partial' : 'paid'),
                'status' => 'completed',
                'created_by' => $userId,
            ]);

            $netHeaderAdjustment = round($additionalCost - $headerDiscount, 2);
            $allocatedAdjustment = 0.0;
            $itemCount = count($data['items']);

            foreach ($data['items'] as $idx => $item) {
                $p = Product::query()->lockForUpdate()->where('is_active', true)->findOrFail($item['product_id']);
                $qty = (float) $item['quantity'];
                $price = (float) $item['unit_price'];
                $itemDiscount = round((float) ($item['discount'] ?? 0), 2);
                $oldStock = (float) $p->current_stock;
                $oldCost = (float) $p->average_cost;
                $line = round($qty * $price - $itemDiscount, 2);

                // Allocate header discount & additional freight/landed cost proportionally so Stock Book === GL INVENTORY_ASSET
                if ($idx === $itemCount - 1) {
                    $lineAdj = round($netHeaderAdjustment - $allocatedAdjustment, 2);
                } else {
                    $share = $subtotal > 0 ? ($line / $subtotal) : (1 / max(1, $itemCount));
                    $lineAdj = round($netHeaderAdjustment * $share, 2);
                    $allocatedAdjustment = round($allocatedAdjustment + $lineAdj, 2);
                }
                $landedLineTotal = max(0.0, round($line + $lineAdj, 2));
                $landedUnitCost = $qty > 0 ? round($landedLineTotal / $qty, 4) : $price;

                $purchase->items()->create([
                    'product_id' => $p->id,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'discount' => $itemDiscount,
                    'line_total' => $line,
                    'previous_average_cost' => $oldCost,
                ]);
                $newCost = ($oldStock + $qty) > 0
                    ? round((($oldStock * $oldCost) + $landedLineTotal) / ($oldStock + $qty), 2)
                    : 0;
                $p->update(['average_cost' => $newCost, 'purchase_price' => $price]);
                $this->stock->move($p, $qty, 0, 'purchase', $purchase, $purchase->purchase_number, round($landedUnitCost, 2), $userId, null, $data['purchase_date']);
            }

            // Double-entry GL posting: DR Inventory Asset / CR AP Control (VENDOR)
            $totalMinor = Money::fromDecimal($total)->minor;
            if ($totalMinor > 0) {
                $tx = $this->accounting()->post(
                    $this->rules()->buildFromRule(
                        ruleCode: 'PROC_DIRECT_PURCHASE',
                        amounts: ['grand_total' => $totalMinor],
                        context: [
                            'supplier_id' => $purchase->supplier_id,
                            'source_document_type' => 'purchase',
                            'source_document_id' => $purchase->id,
                            'description' => "Purchase {$purchase->purchase_number}",
                            'audit_snapshot' => [
                                'purchase_number' => $purchase->purchase_number,
                                'supplier_id' => $purchase->supplier_id,
                                'grand_total_minor' => $totalMinor,
                            ],
                        ],
                        postingDate: $data['purchase_date'],
                        idempotencyKey: "purchase:{$purchase->id}:v1",
                        createdBy: $userId,
                    )
                );
                $purchase->update(['gl_transaction_id' => $tx->id]);
            }

            if ($paid > 0) {
                $payment = Payment::create([
                    'payment_number' => Numbers::next('PV', $data['purchase_date']),
                    'payment_date' => $data['purchase_date'],
                    'payment_type' => 'supplier_payment',
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'amount' => $paid,
                    'payment_method' => $data['payment_method'],
                    'created_by' => $userId,
                ]);

                $paidMinor = Money::fromDecimal($paid)->minor;
                $payTx = $this->accounting()->post(
                    $this->rules()->buildFromRule(
                        ruleCode: 'PROC_VENDOR_PAYMENT',
                        amounts: ['amount' => $paidMinor],
                        context: [
                            'supplier_id' => $purchase->supplier_id,
                            'payment_method' => $data['payment_method'],
                            'source_document_type' => 'payment',
                            'source_document_id' => $payment->id,
                            'description' => "Supplier payment {$payment->payment_number} for {$purchase->purchase_number}",
                            'audit_snapshot' => [
                                'payment_number' => $payment->payment_number,
                                'purchase_id' => $purchase->id,
                                'amount_minor' => $paidMinor,
                            ],
                        ],
                        postingDate: $data['purchase_date'],
                        idempotencyKey: "payment:{$payment->id}:v1",
                        createdBy: $userId,
                    )
                );
                $payment->update(['gl_transaction_id' => $payTx->id]);
            }

            return $purchase->load('supplier', 'items.product', 'payments');
        });
    }

    public function cancel(Purchase $purchase, int $userId): Purchase
    {
        return DB::transaction(function () use ($purchase, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $purchase = Purchase::query()->with('items', 'payments')->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->financial_year_id !== app(FinancialYearContext::class)->requireId()) {
                throw ValidationException::withMessages(['status' => 'A purchase from a closed fiscal year cannot be cancelled.']);
            }
            if ($purchase->status === 'cancelled') {
                throw ValidationException::withMessages(['status' => 'Purchase is already cancelled.']);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $movementDate = $today < $start ? $start : ($today > $end ? $end : $today);

            $cancelSub = (float) $purchase->subtotal;
            $cancelNetAdj = round((float) $purchase->additional_cost - (float) $purchase->discount, 2);
            $cancelAllocated = 0.0;
            $cancelCount = $purchase->items->count();

            foreach ($purchase->items->values() as $idx => $item) {
                $p = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                $beforeQty = (float) $p->current_stock;
                $beforeAvg = (float) $p->average_cost;
                $qty = (float) $item->quantity;
                $line = (float) $item->line_total;

                if ($idx === $cancelCount - 1) {
                    $lineAdj = round($cancelNetAdj - $cancelAllocated, 2);
                } else {
                    $share = $cancelSub > 0 ? ($line / $cancelSub) : (1 / max(1, $cancelCount));
                    $lineAdj = round($cancelNetAdj * $share, 2);
                    $cancelAllocated = round($cancelAllocated + $lineAdj, 2);
                }
                $landedLineTotal = max(0.0, round($line + $lineAdj, 2));
                $landedUnitCost = $qty > 0 ? round($landedLineTotal / $qty, 2) : (float) $item->unit_price;

                $this->stock->move($p, 0, $qty, 'purchase_cancellation', $purchase, $purchase->purchase_number, $landedUnitCost, $userId, null, $movementDate);

                $afterQty = round($beforeQty - $qty, 3);
                $newAvg = $afterQty > 0
                    ? max(0, round((($beforeQty * $beforeAvg) - $landedLineTotal) / $afterQty, 2))
                    : (float) $item->previous_average_cost;
                $p->update(['average_cost' => $newAvg]);
            }

            foreach ($purchase->payments as $payment) {
                if (! $payment->is_reversed && $payment->gl_transaction_id) {
                    $this->accounting()->reverseTransaction($payment->gl_transaction_id, "Purchase {$purchase->purchase_number} cancelled", $userId, $movementDate);
                }
            }

            if ($purchase->gl_transaction_id) {
                $this->accounting()->reverseTransaction($purchase->gl_transaction_id, "Purchase {$purchase->purchase_number} cancelled", $userId, $movementDate);
            }

            $purchase->payments()->update(['is_reversed' => true]);
            $purchase->update(['status' => 'cancelled']);

            return $purchase->fresh(['supplier', 'items.product', 'payments']);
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
