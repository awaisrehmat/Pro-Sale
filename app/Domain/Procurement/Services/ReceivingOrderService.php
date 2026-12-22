<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\Events\GoodsReceiptPosted;
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Product, PurchaseOrder, PurchaseOrderItem, ReceivingOrder};
use App\Services\{FinancialYearService, StockService};
use App\Support\Numbers;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Validation\ValidationException;

class ReceivingOrderService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly AccountingPostingService $accounting,
    ) {}

    /**
     * Post a Goods Receipt (ReceivingOrder) against an APPROVED/PARTIALLY_RECEIVED PO.
     * Atomically updates inventory + weighted-average cost and posts DR Inventory / CR GRNI.
     */
    public function post(array $data, int $userId): ReceivingOrder
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();

            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($data['purchase_order_id']);
            if (! in_array($po->status, ['APPROVED', 'PARTIALLY_RECEIVED'], true)) {
                throw ValidationException::withMessages([
                    'purchase_order_id' => 'Goods receipt requires an APPROVED or PARTIALLY_RECEIVED purchase order.',
                ]);
            }

            // Sort item IDs ascending to guarantee deadlock-safe locking order
            $requested = collect($data['items'])->sortBy('purchase_order_item_id')->values();
            $poItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->whereIn('id', $requested->pluck('purchase_order_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $productIds = $poItems->pluck('product_id')->unique()->sort()->values()->all();
            $products = Product::query()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $totalCostMinor = 0;
            $prepared = [];

            foreach ($requested as $index => $row) {
                /** @var PurchaseOrderItem|null $poItem */
                $poItem = $poItems->get($row['purchase_order_item_id']);
                if (! $poItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.purchase_order_item_id" => 'Purchase order item not found on this PO.',
                    ]);
                }

                $qty = round((float) $row['received_qty'], 3);
                $remaining = round((float) $poItem->ordered_qty - (float) $poItem->received_qty, 3);
                if ($qty <= 0 || $qty > $remaining) {
                    throw ValidationException::withMessages([
                        "items.{$index}.received_qty" => "Received quantity ({$qty}) exceeds remaining PO quantity ({$remaining}).",
                    ]);
                }

                $lineCostMinor = Money::multiplyQuantityByUnitMinor($qty, $poItem->unit_price_minor)->minor;
                $totalCostMinor += $lineCostMinor;

                $prepared[] = [
                    'po_item' => $poItem,
                    'product' => $products->get($poItem->product_id),
                    'received_qty' => $qty,
                    'po_unit_cost_minor' => $poItem->unit_price_minor,
                    'line_cost_minor' => $lineCostMinor,
                ];
            }

            $grn = ReceivingOrder::create([
                'grn_number' => Numbers::next('GRN', $data['received_date']),
                'purchase_order_id' => $po->id,
                'supplier_id' => $po->supplier_id,
                'received_date' => $data['received_date'],
                'status' => 'POSTED',
                'total_cost_minor' => $totalCostMinor,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $entry) {
                /** @var PurchaseOrderItem $poItem */
                $poItem = $entry['po_item'];
                /** @var Product $product */
                $product = $entry['product'];
                $qty = $entry['received_qty'];
                $unitCostDecimal = Money::fromMinor($entry['po_unit_cost_minor'])->toFloat();

                $grn->items()->create([
                    'purchase_order_item_id' => $poItem->id,
                    'product_id' => $product->id,
                    'received_qty' => $qty,
                    'invoiced_qty' => 0,
                    'po_unit_cost_minor' => $entry['po_unit_cost_minor'],
                    'line_cost_minor' => $entry['line_cost_minor'],
                ]);

                $poItem->update(['received_qty' => round((float) $poItem->received_qty + $qty, 3)]);

                // Weighted-average inventory cost update + stock ledger entry
                $oldStock = (float) $product->current_stock;
                $oldCost = (float) $product->average_cost;
                $newCost = ($oldStock + $qty) > 0
                    ? round((($oldStock * $oldCost) + ($qty * $unitCostDecimal)) / ($oldStock + $qty), 2)
                    : 0;
                $product->update(['average_cost' => $newCost, 'purchase_price' => $unitCostDecimal]);

                $this->stock->move(
                    $product,
                    $qty,
                    0,
                    'purchase',
                    $grn,
                    $grn->grn_number,
                    $unitCostDecimal,
                    $userId,
                    null,
                    $data['received_date'],
                );
            }

            $allReceived = $po->items()->get()->every(
                fn (PurchaseOrderItem $i) => round((float) $i->received_qty, 3) >= round((float) $i->ordered_qty, 3)
            );
            $po->update(['status' => $allReceived ? 'RECEIVED' : 'PARTIALLY_RECEIVED']);

            // Synchronous in-transaction GL posting (DR Inventory / CR GRNI)
            Event::dispatch(new GoodsReceiptPosted($grn, $userId));

            return $grn->fresh(['purchaseOrder', 'supplier', 'items.product', 'glTransaction.entries.account']);
        });
    }

    /**
     * Reverse a posted Goods Receipt (only allowed before vendor invoicing).
     */
    public function reverse(ReceivingOrder $grn, string $reason, int $userId): ReceivingOrder
    {
        return DB::transaction(function () use ($grn, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = ReceivingOrder::query()->with('items')->lockForUpdate()->findOrFail($grn->id);

            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Receiving order is already reversed.']);
            }

            if ($locked->items->contains(fn ($i) => (float) $i->invoiced_qty > 0)) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot reverse a receiving order that already has invoiced quantities. Reverse linked vendor invoices first.',
                ]);
            }

            if ($locked->items->contains(fn ($i) => (float) ($i->returned_qty ?? 0) > 0)) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot reverse a receiving order that already has purchase returns. Reverse linked purchase returns first.',
                ]);
            }

            $po = PurchaseOrder::query()->lockForUpdate()->findOrFail($locked->purchase_order_id);
            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $movementDate = $today < $start ? $start : ($today > $end ? $end : $today);

            foreach ($locked->items->sortBy('product_id') as $item) {
                $product = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                $beforeQty = (float) $product->current_stock;
                $beforeAvg = (float) $product->average_cost;
                $qty = (float) $item->received_qty;
                $unitCost = Money::fromMinor($item->po_unit_cost_minor)->toFloat();

                $this->stock->move($product, 0, $qty, 'purchase_cancellation', $locked, $locked->grn_number, $unitCost, $userId, $reason, $movementDate);

                $afterQty = round($beforeQty - $qty, 3);
                $newAvg = $afterQty > 0
                    ? max(0, round((($beforeQty * $beforeAvg) - ($qty * $unitCost)) / $afterQty, 2))
                    : 0;
                $product->update(['average_cost' => $newAvg]);

                $poItem = PurchaseOrderItem::query()->lockForUpdate()->findOrFail($item->purchase_order_item_id);
                $poItem->update(['received_qty' => max(0, round((float) $poItem->received_qty - $qty, 3))]);
            }

            $anyReceived = $po->items()->get()->contains(fn ($i) => (float) $i->received_qty > 0);
            $po->update(['status' => $anyReceived ? 'PARTIALLY_RECEIVED' : 'APPROVED']);

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $movementDate);
            }

            $locked->update(['status' => 'REVERSED']);

            return $locked->fresh(['purchaseOrder', 'supplier', 'items.product', 'glTransaction.reversal']);
        });
    }
}
