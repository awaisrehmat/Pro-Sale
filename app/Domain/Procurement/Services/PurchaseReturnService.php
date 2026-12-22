<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    Product,
    PurchaseReturn,
    ReceivingOrder,
    ReceivingOrderItem,
    VendorInvoice,
    VendorInvoiceItem,
};
use App\Services\{FinancialYearService, StockService};
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseReturnService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly AccountingPostingService $accounting,
        private readonly ChartOfAccountsService $coa,
    ) {}

    /**
     * List purchase returns with summary KPIs.
     */
    public function list(array $filters = []): array
    {
        $query = PurchaseReturn::with([
            'supplier:id,name,phone',
            'receivingOrder:id,grn_number,purchase_order_id',
            'vendorInvoice:id,document_number,supplier_invoice_number',
            'glTransaction:id,journal_number,posting_date',
            'reversalTransaction:id,journal_number,posting_date',
            'creator:id,name',
            'items.product:id,sku,name,unit',
        ])->orderByDesc('id');

        if (! empty($filters['return_type'])) {
            $query->where('return_type', strtoupper((string) $filters['return_type']));
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->where('return_number', 'like', "%{$s}%")
                    ->orWhere('reason', 'like', "%{$s}%")
                    ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$s}%"));
            });
        }

        $items = $query->limit(200)->get();

        $posted = PurchaseReturn::where('status', 'POSTED');
        $kpis = [
            'posted_count' => (clone $posted)->count(),
            'total_debit_note_minor' => (int) (clone $posted)->sum('total_return_minor'),
            'grn_returns_minor' => (int) (clone $posted)->where('return_type', 'GRN_RETURN')->sum('total_return_minor'),
            'invoice_returns_minor' => (int) (clone $posted)->where('return_type', 'INVOICE_RETURN')->sum('total_return_minor'),
        ];

        return [
            'kpis' => $kpis,
            'returns' => $items,
        ];
    }

    /**
     * Returnable GRNs (uninvoiced remaining qty > 0) and Posted Vendor Invoices (returnable invoiced qty > 0).
     */
    public function returnableSources(): array
    {
        $grns = ReceivingOrder::with(['supplier:id,name', 'purchaseOrder:id,po_number', 'items.product:id,sku,name,unit,current_stock'])
            ->where('status', 'POSTED')
            ->whereHas('items', fn ($q) => $q->whereRaw('(received_qty - invoiced_qty - COALESCE(returned_qty, 0)) > 0'))
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(function (ReceivingOrder $grn) {
                $returnableItems = $grn->items->map(function (ReceivingOrderItem $i) {
                    $maxReturn = max(0, round((float) $i->received_qty - (float) $i->invoiced_qty - (float) ($i->returned_qty ?? 0), 3));
                    $stockAvail = (float) ($i->product?->current_stock ?? 0);

                    return [
                        'receiving_order_item_id' => $i->id,
                        'product_id' => $i->product_id,
                        'sku' => $i->product?->sku,
                        'product_name' => $i->product?->name,
                        'unit' => $i->product?->unit ?? 'pcs',
                        'received_qty' => (float) $i->received_qty,
                        'invoiced_qty' => (float) $i->invoiced_qty,
                        'already_returned_qty' => (float) ($i->returned_qty ?? 0),
                        'max_returnable_qty' => min($maxReturn, $stockAvail),
                        'uninvoiced_qty' => $maxReturn,
                        'current_stock' => $stockAvail,
                        'inventory_unit_cost_minor' => $i->po_unit_cost_minor,
                        'vendor_unit_price_minor' => $i->po_unit_cost_minor,
                    ];
                })->filter(fn ($r) => $r['uninvoiced_qty'] > 0)->values();

                return [
                    'id' => $grn->id,
                    'grn_number' => $grn->grn_number,
                    'po_number' => $grn->purchaseOrder?->po_number,
                    'supplier_id' => $grn->supplier_id,
                    'supplier_name' => $grn->supplier?->name,
                    'received_date' => $grn->received_date?->toDateString(),
                    'items' => $returnableItems,
                ];
            })
            ->filter(fn ($g) => $g['items']->isNotEmpty())
            ->values();

        $invoices = VendorInvoice::with(['supplier:id,name', 'receivingOrder:id,grn_number', 'items.product:id,sku,name,unit,current_stock'])
            ->where('status', 'POSTED')
            ->whereHas('items', fn ($q) => $q->whereRaw('(invoiced_qty - COALESCE(returned_qty, 0)) > 0'))
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(function (VendorInvoice $inv) {
                $returnableItems = $inv->items->map(function (VendorInvoiceItem $i) {
                    $maxReturn = max(0, round((float) $i->invoiced_qty - (float) ($i->returned_qty ?? 0), 3));
                    $stockAvail = (float) ($i->product?->current_stock ?? 0);

                    return [
                        'vendor_invoice_item_id' => $i->id,
                        'receiving_order_item_id' => $i->receiving_order_item_id,
                        'product_id' => $i->product_id,
                        'sku' => $i->product?->sku,
                        'product_name' => $i->product?->name,
                        'unit' => $i->product?->unit ?? 'pcs',
                        'invoiced_qty' => (float) $i->invoiced_qty,
                        'already_returned_qty' => (float) ($i->returned_qty ?? 0),
                        'max_returnable_qty' => min($maxReturn, $stockAvail),
                        'returnable_invoice_qty' => $maxReturn,
                        'current_stock' => $stockAvail,
                        'inventory_unit_cost_minor' => $i->po_unit_cost_minor,
                        'vendor_unit_price_minor' => $i->invoice_unit_price_minor,
                    ];
                })->filter(fn ($r) => $r['returnable_invoice_qty'] > 0)->values();

                return [
                    'id' => $inv->id,
                    'document_number' => $inv->document_number,
                    'supplier_invoice_number' => $inv->supplier_invoice_number,
                    'grn_number' => $inv->receivingOrder?->grn_number,
                    'supplier_id' => $inv->supplier_id,
                    'supplier_name' => $inv->supplier?->name,
                    'invoice_date' => $inv->invoice_date?->toDateString(),
                    'due_minor' => $inv->due_minor,
                    'items' => $returnableItems,
                ];
            })
            ->filter(fn ($v) => $v['items']->isNotEmpty())
            ->values();

        return [
            'grns' => $grns,
            'invoices' => $invoices,
        ];
    }

    /**
     * Post a Purchase Return / Vendor Debit Note against an uninvoiced GRN or a posted Vendor Invoice.
     */
    public function post(array $data, int $userId): PurchaseReturn
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->coa->ensureSeededForActiveCompany();

            $returnType = strtoupper((string) $data['return_type']);
            if (! in_array($returnType, ['GRN_RETURN', 'INVOICE_RETURN'], true)) {
                throw ValidationException::withMessages(['return_type' => 'Return type must be GRN_RETURN or INVOICE_RETURN.']);
            }

            if ($returnType === 'GRN_RETURN') {
                return $this->postGrnReturn($data, $userId);
            }

            return $this->postInvoiceReturn($data, $userId);
        });
    }

    private function postGrnReturn(array $data, int $userId): PurchaseReturn
    {
        $grn = ReceivingOrder::query()->lockForUpdate()->findOrFail($data['receiving_order_id']);
        if ($grn->status !== 'POSTED') {
            throw ValidationException::withMessages(['receiving_order_id' => 'Purchase returns can only target a POSTED GRN.']);
        }

        $requested = collect($data['items'])->sortBy('receiving_order_item_id')->values();
        $grnItems = ReceivingOrderItem::query()
            ->where('receiving_order_id', $grn->id)
            ->whereIn('id', $requested->pluck('receiving_order_item_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $products = Product::query()
            ->whereIn('id', $grnItems->pluck('product_id')->unique()->sort()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $prepared = [];
        $totalInventoryMinor = 0;

        foreach ($requested as $index => $row) {
            /** @var ReceivingOrderItem|null $grnItem */
            $grnItem = $grnItems->get($row['receiving_order_item_id']);
            if (! $grnItem) {
                throw ValidationException::withMessages([
                    "items.{$index}.receiving_order_item_id" => 'Selected GRN item does not belong to this receiving order.',
                ]);
            }

            $qty = round((float) $row['returned_qty'], 3);
            $maxUninvoiced = round((float) $grnItem->received_qty - (float) $grnItem->invoiced_qty - (float) ($grnItem->returned_qty ?? 0), 3);
            if ($qty <= 0 || $qty > $maxUninvoiced) {
                throw ValidationException::withMessages([
                    "items.{$index}.returned_qty" => "Return quantity ({$qty}) exceeds uninvoiced GRN quantity ({$maxUninvoiced}).",
                ]);
            }

            $lineMinor = Money::multiplyQuantityByUnitMinor($qty, $grnItem->po_unit_cost_minor)->minor;
            $totalInventoryMinor += $lineMinor;

            $prepared[] = [
                'grn_item' => $grnItem,
                'product' => $products->get($grnItem->product_id),
                'returned_qty' => $qty,
                'unit_minor' => $grnItem->po_unit_cost_minor,
                'line_minor' => $lineMinor,
                'condition_notes' => $row['condition_notes'] ?? null,
            ];
        }

        $return = PurchaseReturn::create([
            'return_number' => Numbers::next('PRN', $data['return_date']),
            'return_type' => 'GRN_RETURN',
            'supplier_id' => $grn->supplier_id,
            'receiving_order_id' => $grn->id,
            'vendor_invoice_id' => null,
            'return_date' => $data['return_date'],
            'status' => 'POSTED',
            'reason' => trim((string) $data['reason']),
            'notes' => $data['notes'] ?? null,
            'total_inventory_minor' => $totalInventoryMinor,
            'total_variance_minor' => 0,
            'total_return_minor' => $totalInventoryMinor,
            'created_by' => $userId,
        ]);

        foreach ($prepared as $entry) {
            /** @var ReceivingOrderItem $grnItem */
            $grnItem = $entry['grn_item'];
            /** @var Product $product */
            $product = $entry['product'];
            $qty = $entry['returned_qty'];
            $unitCostDecimal = Money::fromMinor($entry['unit_minor'])->toFloat();

            $return->items()->create([
                'receiving_order_item_id' => $grnItem->id,
                'vendor_invoice_item_id' => null,
                'product_id' => $product->id,
                'returned_qty' => $qty,
                'inventory_unit_cost_minor' => $entry['unit_minor'],
                'vendor_unit_price_minor' => $entry['unit_minor'],
                'inventory_line_minor' => $entry['line_minor'],
                'variance_line_minor' => 0,
                'vendor_line_minor' => $entry['line_minor'],
                'condition_notes' => $entry['condition_notes'],
            ]);

            $grnItem->update([
                'returned_qty' => round((float) ($grnItem->returned_qty ?? 0) + $qty, 3),
            ]);

            $this->decrementStockSafely($product, $qty, $unitCostDecimal, 'purchase_return', $return, $return->return_number, $userId, $return->reason, $data['return_date']);
        }

        // GL Posting: DR GRNI_CLEARING (VENDOR) / CR INVENTORY_ASSET
        $builder = JournalEntryBuilder::forEvent(
            eventType: 'PROC_PURCHASE_RETURN_GRN',
            postingDate: $data['return_date'],
            idempotencyKey: "purchase_return:{$return->id}:v1",
            createdBy: $userId,
        )
            ->source('purchase_return', $return->id)
            ->description("Purchase return {$return->return_number} against {$grn->grn_number}: {$return->reason}")
            ->auditSnapshot([
                'return_number' => $return->return_number,
                'return_type' => 'GRN_RETURN',
                'receiving_order_id' => $grn->id,
                'supplier_id' => $grn->supplier_id,
                'total_return_minor' => $totalInventoryMinor,
            ])
            ->debit(
                SystemAccountTag::GRNI_CLEARING,
                $totalInventoryMinor,
                SubledgerType::VENDOR,
                $grn->supplier_id,
                "GRNI clearing reversal for {$return->return_number}"
            )
            ->credit(
                SystemAccountTag::INVENTORY_ASSET,
                $totalInventoryMinor,
                null,
                null,
                "Inventory return out for {$return->return_number}"
            );

        $tx = $this->accounting->post($builder);
        $return->update(['gl_transaction_id' => $tx->id]);

        return $return->fresh(['supplier', 'receivingOrder', 'vendorInvoice', 'items.product', 'glTransaction.entries.account']);
    }

    private function postInvoiceReturn(array $data, int $userId): PurchaseReturn
    {
        $invoice = VendorInvoice::query()->lockForUpdate()->findOrFail($data['vendor_invoice_id']);
        if ($invoice->status !== 'POSTED') {
            throw ValidationException::withMessages(['vendor_invoice_id' => 'Vendor debit note returns require a POSTED vendor invoice.']);
        }

        $requested = collect($data['items'])->sortBy('vendor_invoice_item_id')->values();
        $invItems = VendorInvoiceItem::query()
            ->where('vendor_invoice_id', $invoice->id)
            ->whereIn('id', $requested->pluck('vendor_invoice_item_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $products = Product::query()
            ->whereIn('id', $invItems->pluck('product_id')->unique()->sort()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $prepared = [];
        $totalInventoryMinor = 0;
        $totalVendorMinor = 0;
        $totalVarianceMinor = 0;

        foreach ($requested as $index => $row) {
            /** @var VendorInvoiceItem|null $invItem */
            $invItem = $invItems->get($row['vendor_invoice_item_id']);
            if (! $invItem) {
                throw ValidationException::withMessages([
                    "items.{$index}.vendor_invoice_item_id" => 'Selected invoice item does not belong to this vendor invoice.',
                ]);
            }

            $qty = round((float) $row['returned_qty'], 3);
            $maxReturnable = round((float) $invItem->invoiced_qty - (float) ($invItem->returned_qty ?? 0), 3);
            if ($qty <= 0 || $qty > $maxReturnable) {
                throw ValidationException::withMessages([
                    "items.{$index}.returned_qty" => "Return quantity ({$qty}) exceeds remaining invoiced quantity ({$maxReturnable}).",
                ]);
            }

            $invLineMinor = Money::multiplyQuantityByUnitMinor($qty, $invItem->po_unit_cost_minor)->minor;
            $vendorLineMinor = Money::multiplyQuantityByUnitMinor($qty, $invItem->invoice_unit_price_minor)->minor;
            $varianceMinor = $vendorLineMinor - $invLineMinor;

            $totalInventoryMinor += $invLineMinor;
            $totalVendorMinor += $vendorLineMinor;
            $totalVarianceMinor += $varianceMinor;

            $prepared[] = [
                'inv_item' => $invItem,
                'product' => $products->get($invItem->product_id),
                'returned_qty' => $qty,
                'inventory_unit_cost_minor' => $invItem->po_unit_cost_minor,
                'vendor_unit_price_minor' => $invItem->invoice_unit_price_minor,
                'inventory_line_minor' => $invLineMinor,
                'variance_line_minor' => $varianceMinor,
                'vendor_line_minor' => $vendorLineMinor,
                'condition_notes' => $row['condition_notes'] ?? null,
            ];
        }

        $return = PurchaseReturn::create([
            'return_number' => Numbers::next('PRN', $data['return_date']),
            'return_type' => 'INVOICE_RETURN',
            'supplier_id' => $invoice->supplier_id,
            'receiving_order_id' => $invoice->receiving_order_id,
            'vendor_invoice_id' => $invoice->id,
            'return_date' => $data['return_date'],
            'status' => 'POSTED',
            'reason' => trim((string) $data['reason']),
            'notes' => $data['notes'] ?? null,
            'total_inventory_minor' => $totalInventoryMinor,
            'total_variance_minor' => $totalVarianceMinor,
            'total_return_minor' => $totalVendorMinor,
            'created_by' => $userId,
        ]);

        foreach ($prepared as $entry) {
            /** @var VendorInvoiceItem $invItem */
            $invItem = $entry['inv_item'];
            /** @var Product $product */
            $product = $entry['product'];
            $qty = $entry['returned_qty'];
            $unitCostDecimal = Money::fromMinor($entry['inventory_unit_cost_minor'])->toFloat();

            $return->items()->create([
                'receiving_order_item_id' => $invItem->receiving_order_item_id,
                'vendor_invoice_item_id' => $invItem->id,
                'product_id' => $product->id,
                'returned_qty' => $qty,
                'inventory_unit_cost_minor' => $entry['inventory_unit_cost_minor'],
                'vendor_unit_price_minor' => $entry['vendor_unit_price_minor'],
                'inventory_line_minor' => $entry['inventory_line_minor'],
                'variance_line_minor' => $entry['variance_line_minor'],
                'vendor_line_minor' => $entry['vendor_line_minor'],
                'condition_notes' => $entry['condition_notes'],
            ]);

            $invItem->update([
                'returned_qty' => round((float) ($invItem->returned_qty ?? 0) + $qty, 3),
            ]);

            $this->decrementStockSafely($product, $qty, $unitCostDecimal, 'purchase_return', $return, $return->return_number, $userId, $return->reason, $data['return_date']);
        }

        $newReturnedMinor = (int) ($invoice->returned_minor ?? 0) + $totalVendorMinor;
        $invoice->update([
            'returned_minor' => $newReturnedMinor,
            'due_minor' => max(0, $invoice->grand_total_minor - $invoice->paid_minor - $newReturnedMinor),
        ]);

        // GL Posting: DR AP_CONTROL (VENDOR) / CR INVENTORY_ASSET (+ CR/DR PPV if invoice price != PO cost)
        $builder = JournalEntryBuilder::forEvent(
            eventType: 'PROC_PURCHASE_RETURN_INVOICE',
            postingDate: $data['return_date'],
            idempotencyKey: "purchase_return:{$return->id}:v1",
            createdBy: $userId,
        )
            ->source('purchase_return', $return->id)
            ->description("Vendor debit note {$return->return_number} against {$invoice->document_number}: {$return->reason}")
            ->auditSnapshot([
                'return_number' => $return->return_number,
                'return_type' => 'INVOICE_RETURN',
                'vendor_invoice_id' => $invoice->id,
                'supplier_id' => $invoice->supplier_id,
                'total_inventory_minor' => $totalInventoryMinor,
                'total_variance_minor' => $totalVarianceMinor,
                'total_return_minor' => $totalVendorMinor,
            ])
            ->debit(
                SystemAccountTag::AP_CONTROL,
                $totalVendorMinor,
                SubledgerType::VENDOR,
                $invoice->supplier_id,
                "Vendor debit note {$return->return_number}"
            )
            ->credit(
                SystemAccountTag::INVENTORY_ASSET,
                $totalInventoryMinor,
                null,
                null,
                "Inventory returned on {$return->return_number}"
            );

        if ($totalVarianceMinor > 0) {
            $builder->credit(
                SystemAccountTag::PURCHASE_PRICE_VARIANCE,
                $totalVarianceMinor,
                null,
                null,
                "PPV reversal on {$return->return_number}"
            );
        } elseif ($totalVarianceMinor < 0) {
            $builder->debit(
                SystemAccountTag::PURCHASE_PRICE_VARIANCE,
                abs($totalVarianceMinor),
                null,
                null,
                "Favorable PPV reversal on {$return->return_number}"
            );
        }

        $tx = $this->accounting->post($builder);
        $return->update(['gl_transaction_id' => $tx->id]);

        return $return->fresh(['supplier', 'receivingOrder', 'vendorInvoice', 'items.product', 'glTransaction.entries.account']);
    }

    /**
     * Reverse a posted Purchase Return (restores stock, GRN/Invoice counters, and posts GL mirror reversal).
     */
    public function reverse(PurchaseReturn $return, string $reason, int $userId): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = PurchaseReturn::query()->with('items')->lockForUpdate()->findOrFail($return->id);

            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Purchase return is already reversed.']);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            foreach ($locked->items->sortBy('product_id') as $item) {
                $product = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                $qty = (float) $item->returned_qty;
                $unitCost = Money::fromMinor($item->inventory_unit_cost_minor)->toFloat();

                $oldStock = (float) $product->current_stock;
                $oldAvg = (float) $product->average_cost;
                $newAvg = ($oldStock + $qty) > 0
                    ? round((($oldStock * $oldAvg) + ($qty * $unitCost)) / ($oldStock + $qty), 2)
                    : $unitCost;
                $product->update(['average_cost' => $newAvg]);

                $this->stock->move(
                    $product,
                    $qty,
                    0,
                    'purchase_return_reversal',
                    $locked,
                    $locked->return_number,
                    $unitCost,
                    $userId,
                    $reason,
                    $reversalDate
                );

                if ($locked->return_type === 'GRN_RETURN' && $item->receiving_order_item_id) {
                    $grnItem = ReceivingOrderItem::query()->lockForUpdate()->findOrFail($item->receiving_order_item_id);
                    $grnItem->update([
                        'returned_qty' => max(0, round((float) ($grnItem->returned_qty ?? 0) - $qty, 3)),
                    ]);
                }

                if ($locked->return_type === 'INVOICE_RETURN' && $item->vendor_invoice_item_id) {
                    $invItem = VendorInvoiceItem::query()->lockForUpdate()->findOrFail($item->vendor_invoice_item_id);
                    $invItem->update([
                        'returned_qty' => max(0, round((float) ($invItem->returned_qty ?? 0) - $qty, 3)),
                    ]);
                }
            }

            if ($locked->return_type === 'INVOICE_RETURN' && $locked->vendor_invoice_id) {
                $invoice = VendorInvoice::query()->lockForUpdate()->findOrFail($locked->vendor_invoice_id);
                $restoredReturned = max(0, (int) ($invoice->returned_minor ?? 0) - $locked->total_return_minor);
                $invoice->update([
                    'returned_minor' => $restoredReturned,
                    'due_minor' => max(0, $invoice->grand_total_minor - $invoice->paid_minor - $restoredReturned),
                ]);
            }

            $revTxId = null;
            if ($locked->gl_transaction_id) {
                $revTx = $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $reversalDate);
                $revTxId = $revTx->id;
            }

            $locked->update([
                'status' => 'REVERSED',
                'reversal_transaction_id' => $revTxId,
                'reversed_by' => $userId,
                'reversed_at' => now(),
                'reversal_reason' => trim($reason),
            ]);

            return $locked->fresh(['supplier', 'receivingOrder', 'vendorInvoice', 'items.product', 'glTransaction', 'reversalTransaction']);
        });
    }

    private function decrementStockSafely(
        Product $product,
        float $qty,
        float $unitCost,
        string $movementType,
        object $reference,
        string $refNumber,
        int $userId,
        string $notes,
        string $movementDate
    ): void {
        $beforeQty = (float) $product->current_stock;
        $beforeAvg = (float) $product->average_cost;

        $this->stock->move($product, 0, $qty, $movementType, $reference, $refNumber, $unitCost, $userId, $notes, $movementDate);

        $afterQty = round($beforeQty - $qty, 3);
        $newAvg = $afterQty > 0
            ? max(0, round((($beforeQty * $beforeAvg) - ($qty * $unitCost)) / $afterQty, 2))
            : 0;
        $product->update(['average_cost' => $newAvg]);
    }
}
