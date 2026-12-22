<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\Events\VendorInvoiceVerified;
use App\Domain\Accounting\Services\{AccountingPostingService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ReceivingOrder, ReceivingOrderItem, Transaction, VendorInvoice};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Validation\ValidationException;

class VendorInvoiceService
{
    public function __construct(
        private readonly AccountingPostingService $accounting,
        private readonly PostingRuleEngine $rules,
    ) {}

    /**
     * Verify & post a Vendor Invoice (3-way match against ReceivingOrder).
     * Clears GRNI to 0 for matched qty, routes price variance to PPV, credits AP Control.
     */
    public function verifyAndPost(array $data, int $userId): VendorInvoice
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();

            $grn = ReceivingOrder::query()->lockForUpdate()->findOrFail($data['receiving_order_id']);
            if ($grn->status !== 'POSTED') {
                throw ValidationException::withMessages(['receiving_order_id' => 'Vendor invoice can only match a POSTED receiving order.']);
            }

            $requested = collect($data['items'])->sortBy('receiving_order_item_id')->values();
            $grnItems = ReceivingOrderItem::query()
                ->where('receiving_order_id', $grn->id)
                ->whereIn('id', $requested->pluck('receiving_order_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $totalGrniMatched = 0;
            $totalLinesMinor = 0;
            $totalVariance = 0;
            $prepared = [];

            foreach ($requested as $index => $row) {
                /** @var ReceivingOrderItem|null $grnItem */
                $grnItem = $grnItems->get($row['receiving_order_item_id']);
                if (! $grnItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.receiving_order_item_id" => 'Receiving order item not found on this GRN.',
                    ]);
                }

                $qty = round((float) $row['invoiced_qty'], 3);
                $remaining = round((float) $grnItem->received_qty - (float) $grnItem->invoiced_qty - (float) ($grnItem->returned_qty ?? 0), 3);
                if ($qty <= 0 || $qty > $remaining) {
                    throw ValidationException::withMessages([
                        "items.{$index}.invoiced_qty" => "Invoiced quantity ({$qty}) exceeds uninvoiced GRN quantity ({$remaining}).",
                    ]);
                }

                $invoiceUnitMinor = isset($row['invoice_unit_price_minor'])
                    ? (int) $row['invoice_unit_price_minor']
                    : Money::fromDecimal($row['invoice_unit_price'])->minor;

                $grniMatchedMinor = Money::multiplyQuantityByUnitMinor($qty, $grnItem->po_unit_cost_minor)->minor;
                $lineTotalMinor = Money::multiplyQuantityByUnitMinor($qty, $invoiceUnitMinor)->minor;
                $varianceMinor = $lineTotalMinor - $grniMatchedMinor;

                $totalGrniMatched += $grniMatchedMinor;
                $totalLinesMinor += $lineTotalMinor;
                $totalVariance += $varianceMinor;

                $prepared[] = [
                    'grn_item' => $grnItem,
                    'invoiced_qty' => $qty,
                    'po_unit_cost_minor' => $grnItem->po_unit_cost_minor,
                    'invoice_unit_price_minor' => $invoiceUnitMinor,
                    'grni_matched_minor' => $grniMatchedMinor,
                    'line_total_minor' => $lineTotalMinor,
                    'variance_minor' => $varianceMinor,
                ];
            }

            $taxMinor = isset($data['tax_minor'])
                ? (int) $data['tax_minor']
                : Money::fromDecimal($data['tax'] ?? 0)->minor;

            $grandTotalMinor = $totalLinesMinor + $taxMinor;

            $invoice = VendorInvoice::create([
                'document_number' => Numbers::next('VI', $data['invoice_date']),
                'supplier_invoice_number' => $data['supplier_invoice_number'],
                'receiving_order_id' => $grn->id,
                'supplier_id' => $grn->supplier_id,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? null,
                'status' => 'POSTED',
                'grni_matched_minor' => $totalGrniMatched,
                'variance_minor' => $totalVariance,
                'tax_minor' => $taxMinor,
                'grand_total_minor' => $grandTotalMinor,
                'paid_minor' => 0,
                'due_minor' => $grandTotalMinor,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
                'approved_by' => $data['approved_by'] ?? $userId,
            ]);

            foreach ($prepared as $entry) {
                /** @var ReceivingOrderItem $grnItem */
                $grnItem = $entry['grn_item'];
                $invoice->items()->create([
                    'receiving_order_item_id' => $grnItem->id,
                    'product_id' => $grnItem->product_id,
                    'invoiced_qty' => $entry['invoiced_qty'],
                    'po_unit_cost_minor' => $entry['po_unit_cost_minor'],
                    'invoice_unit_price_minor' => $entry['invoice_unit_price_minor'],
                    'grni_matched_minor' => $entry['grni_matched_minor'],
                    'line_total_minor' => $entry['line_total_minor'],
                    'variance_minor' => $entry['variance_minor'],
                ]);

                $grnItem->update([
                    'invoiced_qty' => round((float) $grnItem->invoiced_qty + $entry['invoiced_qty'], 3),
                ]);
            }

            // Synchronous in-transaction GL posting (DR GRNI + DR/CR PPV + DR Tax / CR AP Control)
            Event::dispatch(new VendorInvoiceVerified($invoice, $userId));

            return $invoice->fresh(['receivingOrder', 'supplier', 'items.product', 'glTransaction.entries.account']);
        });
    }

    /**
     * Record a vendor payment against a posted VendorInvoice (DR AP Control / CR Cash or Bank).
     */
    public function recordPayment(VendorInvoice $invoice, array $data, int $userId): Transaction
    {
        return DB::transaction(function () use ($invoice, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = VendorInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status !== 'POSTED') {
                throw ValidationException::withMessages(['status' => 'Payments can only be applied to a POSTED vendor invoice.']);
            }

            $amountMinor = isset($data['amount_minor'])
                ? (int) $data['amount_minor']
                : Money::fromDecimal($data['amount'])->minor;

            if ($amountMinor <= 0 || $amountMinor > $locked->due_minor) {
                throw ValidationException::withMessages([
                    'amount' => 'Payment amount must be positive and cannot exceed remaining invoice balance.',
                ]);
            }

            $idempotencyKey = $data['idempotency_key']
                ?? "vendor_invoice_payment:{$locked->id}:".($locked->paid_minor + $amountMinor).':'.$data['payment_date'];

            $builder = $this->rules->buildFromRule(
                ruleCode: 'PROC_VENDOR_PAYMENT',
                amounts: ['amount' => $amountMinor],
                context: [
                    'supplier_id' => $locked->supplier_id,
                    'payment_method' => $data['payment_method'],
                    'source_document_type' => 'vendor_invoice_payment',
                    'source_document_id' => $locked->id,
                    'description' => "Vendor payment for {$locked->document_number}",
                    'audit_snapshot' => [
                        'document_number' => $locked->document_number,
                        'supplier_id' => $locked->supplier_id,
                        'amount_minor' => $amountMinor,
                        'payment_method' => $data['payment_method'],
                        'reference_number' => $data['reference_number'] ?? null,
                    ],
                ],
                postingDate: $data['payment_date'],
                idempotencyKey: $idempotencyKey,
                createdBy: $userId,
            );

            $tx = $this->accounting->post($builder);

            $paid = $locked->paid_minor + $amountMinor;
            $locked->update([
                'paid_minor' => $paid,
                'due_minor' => max(0, $locked->grand_total_minor - $paid - (int) ($locked->returned_minor ?? 0)),
            ]);

            return $tx;
        });
    }

    /**
     * Reverse a posted VendorInvoice (only allowed before payments are applied).
     */
    public function reverse(VendorInvoice $invoice, string $reason, int $userId): VendorInvoice
    {
        return DB::transaction(function () use ($invoice, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = VendorInvoice::query()->with('items')->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->financial_year_id !== $year->id) {
                throw ValidationException::withMessages(['status' => 'A vendor invoice from a closed fiscal year cannot be reversed.']);
            }
            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Vendor invoice is already reversed.']);
            }
            if ($locked->paid_minor > 0) {
                throw ValidationException::withMessages(['status' => 'Cannot reverse a vendor invoice that already has payments applied.']);
            }
            if ((int) ($locked->returned_minor ?? 0) > 0) {
                throw ValidationException::withMessages(['status' => 'Cannot reverse a vendor invoice that already has purchase returns. Reverse linked purchase returns first.']);
            }

            foreach ($locked->items->sortBy('receiving_order_item_id') as $item) {
                $grnItem = ReceivingOrderItem::query()->lockForUpdate()->findOrFail($item->receiving_order_item_id);
                $grnItem->update([
                    'invoiced_qty' => max(0, round((float) $grnItem->invoiced_qty - (float) $item->invoiced_qty, 3)),
                ]);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $reversalDate);
            }

            $locked->update(['status' => 'REVERSED', 'due_minor' => 0]);

            return $locked->fresh(['receivingOrder', 'supplier', 'items.product', 'glTransaction.reversal']);
        });
    }
}
