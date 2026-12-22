<?php

namespace App\Domain\Sales\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Product, Sale, SaleItem, SalesReturn};
use App\Services\{FinancialYearService, StockService};
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesReturnService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly AccountingPostingService $accounting,
        private readonly ChartOfAccountsService $coa,
    ) {}

    public function list(array $filters = []): array
    {
        $q = SalesReturn::with([
            'sale:id,sale_number,sale_date,grand_total,due_amount',
            'customer:id,name,phone',
            'glTransaction:id,journal_number,posting_date',
            'reversalTransaction:id,journal_number,posting_date',
            'creator:id,name',
            'items.product:id,sku,name,unit',
        ])->orderByDesc('id');

        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['refund_mode'])) {
            $q->where('refund_mode', strtoupper((string) $filters['refund_mode']));
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(function ($sub) use ($s) {
                $sub->where('return_number', 'like', "%{$s}%")
                    ->orWhere('reason', 'like', "%{$s}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%"))
                    ->orWhereHas('sale', fn ($sq) => $sq->where('sale_number', 'like', "%{$s}%"));
            });
        }

        $items = $q->limit(200)->get();
        $posted = SalesReturn::where('status', 'POSTED');

        return [
            'kpis' => [
                'posted_count' => (clone $posted)->count(),
                'total_credit_minor' => (int) (clone $posted)->sum('total_credit_minor'),
                'ar_credit_minor' => (int) (clone $posted)->where('refund_mode', 'AR_CREDIT')->sum('total_credit_minor'),
                'cash_bank_refund_minor' => (int) (clone $posted)->whereIn('refund_mode', ['CASH_REFUND', 'BANK_REFUND'])->sum('total_credit_minor'),
            ],
            'returns' => $items,
        ];
    }

    /**
     * Completed sales invoices that still have returnable item quantities.
     */
    public function returnableSales(): array
    {
        return Sale::with(['customer:id,name', 'items.product:id,sku,name,unit'])
            ->where('status', 'completed')
            ->whereHas('items', fn ($q) => $q->whereRaw('(quantity - COALESCE(returned_qty, 0)) > 0'))
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(function (Sale $sale) {
                $returnableItems = $sale->items->map(function (SaleItem $i) {
                    $maxReturn = max(0, round((float) $i->quantity - (float) ($i->returned_qty ?? 0), 3));
                    $unitPriceMinor = Money::fromDecimal((float) $i->unit_price)->minor;
                    $lineDiscMinor = Money::fromDecimal((float) ($i->discount ?? 0))->minor;
                    $unitCostMinor = Money::fromDecimal((float) ($i->unit_cost ?? 0))->minor;

                    return [
                        'sale_item_id' => $i->id,
                        'product_id' => $i->product_id,
                        'sku' => $i->product?->sku,
                        'product_name' => $i->product?->name,
                        'unit' => $i->product?->unit ?? 'pcs',
                        'sold_qty' => (float) $i->quantity,
                        'already_returned_qty' => (float) ($i->returned_qty ?? 0),
                        'max_returnable_qty' => $maxReturn,
                        'unit_price_minor' => $unitPriceMinor,
                        'line_discount_minor' => $lineDiscMinor,
                        'unit_cost_minor' => $unitCostMinor,
                    ];
                })->filter(fn ($r) => $r['max_returnable_qty'] > 0)->values();

                return [
                    'id' => $sale->id,
                    'sale_number' => $sale->sale_number,
                    'sale_date' => $sale->sale_date?->toDateString(),
                    'customer_id' => $sale->customer_id,
                    'customer_name' => $sale->customer?->name,
                    'subtotal_minor' => Money::fromDecimal((float) $sale->subtotal)->minor,
                    'discount_minor' => Money::fromDecimal((float) $sale->discount)->minor,
                    'tax_minor' => Money::fromDecimal((float) $sale->tax)->minor,
                    'grand_total_minor' => Money::fromDecimal((float) $sale->grand_total)->minor,
                    'paid_minor' => Money::fromDecimal((float) $sale->paid_amount)->minor,
                    'due_minor' => Money::fromDecimal((float) $sale->due_amount)->minor,
                    'items' => $returnableItems,
                ];
            })
            ->filter(fn ($s) => $s['items']->isNotEmpty())
            ->values()
            ->all();
    }

    /**
     * Post a Sales Return / Customer Credit Note atomically (Stock restock + Revenue/Tax/AR/COGS GL).
     */
    public function post(array $data, int $userId): SalesReturn
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->coa->ensureSeededForActiveCompany();

            $sale = Sale::query()->lockForUpdate()->findOrFail($data['sale_id']);
            if ($sale->status !== 'completed') {
                throw ValidationException::withMessages(['sale_id' => 'Sales returns can only target a completed sales invoice.']);
            }

            $refundMode = strtoupper((string) ($data['refund_mode'] ?? 'AR_CREDIT'));
            if (! in_array($refundMode, ['AR_CREDIT', 'CASH_REFUND', 'BANK_REFUND'], true)) {
                throw ValidationException::withMessages(['refund_mode' => 'Invalid refund mode.']);
            }

            $requested = collect($data['items'])->sortBy('sale_item_id')->values();
            $saleItems = SaleItem::query()
                ->where('sale_id', $sale->id)
                ->whereIn('id', $requested->pluck('sale_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $products = Product::query()
                ->whereIn('id', $saleItems->pluck('product_id')->unique()->sort()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $prepared = [];
            $subtotalMinor = 0;
            $totalCogsMinor = 0;

            foreach ($requested as $index => $row) {
                /** @var SaleItem|null $saleItem */
                $saleItem = $saleItems->get($row['sale_item_id']);
                if (! $saleItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.sale_item_id" => 'Selected item does not belong to this sales invoice.',
                    ]);
                }

                $qty = round((float) $row['returned_qty'], 3);
                $maxReturn = round((float) $saleItem->quantity - (float) ($saleItem->returned_qty ?? 0), 3);
                if ($qty <= 0 || $qty > $maxReturn) {
                    throw ValidationException::withMessages([
                        "items.{$index}.returned_qty" => "Return quantity ({$qty}) exceeds remaining returnable quantity ({$maxReturn}).",
                    ]);
                }

                $unitPriceMinor = Money::fromDecimal((float) $saleItem->unit_price)->minor;
                $ratio = (float) $saleItem->quantity > 0 ? ($qty / (float) $saleItem->quantity) : 0;
                $lineDiscountMinor = (int) round(Money::fromDecimal((float) ($saleItem->discount ?? 0))->minor * $ratio);
                $grossMinor = Money::multiplyQuantityByUnitMinor($qty, $unitPriceMinor)->minor;
                $lineTotalMinor = max(0, $grossMinor - $lineDiscountMinor);

                $restock = array_key_exists('restock', $row) ? (bool) $row['restock'] : true;
                $unitCostMinor = Money::fromDecimal((float) ($saleItem->unit_cost ?? 0))->minor;
                $cogsLineMinor = $restock
                    ? Money::multiplyQuantityByUnitMinor($qty, $unitCostMinor)->minor
                    : 0;

                $subtotalMinor += $lineTotalMinor;
                $totalCogsMinor += $cogsLineMinor;

                $prepared[] = [
                    'sale_item' => $saleItem,
                    'product' => $products->get($saleItem->product_id),
                    'returned_qty' => $qty,
                    'unit_price_minor' => $unitPriceMinor,
                    'line_discount_minor' => $lineDiscountMinor,
                    'line_total_minor' => $lineTotalMinor,
                    'unit_cost_minor' => $unitCostMinor,
                    'cogs_line_minor' => $cogsLineMinor,
                    'restock' => $restock,
                ];
            }

            // Pro-rate header discount & sales tax based on returned share of invoice subtotal
            $saleSubMinor = Money::fromDecimal((float) $sale->subtotal)->minor;
            $saleHeaderDiscMinor = Money::fromDecimal((float) $sale->discount)->minor;
            $saleTaxMinor = Money::fromDecimal((float) $sale->tax)->minor;
            $share = $saleSubMinor > 0 ? min(1.0, $subtotalMinor / $saleSubMinor) : 0.0;

            $discountMinor = (int) round($saleHeaderDiscMinor * $share);
            $taxMinor = (int) round($saleTaxMinor * $share);
            $totalCreditMinor = $subtotalMinor - $discountMinor + $taxMinor;

            // Commercial guard: Cumulative Cash/Bank refunds cannot exceed what customer actually paid on this invoice
            if (in_array($refundMode, ['CASH_REFUND', 'BANK_REFUND'], true)) {
                $paidMinor = Money::fromDecimal((float) $sale->paid_amount)->minor;
                $alreadyRefundedMinor = (int) SalesReturn::where('sale_id', $sale->id)
                    ->where('status', 'POSTED')
                    ->whereIn('refund_mode', ['CASH_REFUND', 'BANK_REFUND'])
                    ->sum('total_credit_minor');
                $remainingRefundableMinor = max(0, $paidMinor - $alreadyRefundedMinor);
                if ($totalCreditMinor > $remainingRefundableMinor) {
                    throw ValidationException::withMessages([
                        'refund_mode' => 'Direct Cash/Bank refund cannot exceed the remaining unrefunded paid amount on this invoice. Use AR Credit Note instead.',
                    ]);
                }
            }

            $return = SalesReturn::create([
                'return_number' => Numbers::next('SRN', $data['return_date']),
                'sale_id' => $sale->id,
                'customer_id' => $sale->customer_id,
                'return_date' => $data['return_date'],
                'refund_mode' => $refundMode,
                'status' => 'POSTED',
                'reason' => trim((string) $data['reason']),
                'notes' => $data['notes'] ?? null,
                'subtotal_minor' => $subtotalMinor,
                'discount_minor' => $discountMinor,
                'tax_minor' => $taxMinor,
                'total_credit_minor' => $totalCreditMinor,
                'total_cogs_minor' => $totalCogsMinor,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $entry) {
                /** @var SaleItem $saleItem */
                $saleItem = $entry['sale_item'];
                /** @var Product $product */
                $product = $entry['product'];
                $qty = $entry['returned_qty'];

                $return->items()->create([
                    'sale_item_id' => $saleItem->id,
                    'product_id' => $product->id,
                    'returned_qty' => $qty,
                    'unit_price_minor' => $entry['unit_price_minor'],
                    'line_discount_minor' => $entry['line_discount_minor'],
                    'line_total_minor' => $entry['line_total_minor'],
                    'unit_cost_minor' => $entry['unit_cost_minor'],
                    'cogs_line_minor' => $entry['cogs_line_minor'],
                    'restock' => $entry['restock'],
                ]);

                $saleItem->update([
                    'returned_qty' => round((float) ($saleItem->returned_qty ?? 0) + $qty, 3),
                ]);

                if ($entry['restock']) {
                    $unitCostDecimal = Money::fromMinor($entry['unit_cost_minor'])->toFloat();
                    $oldStock = (float) $product->current_stock;
                    $oldAvg = (float) $product->average_cost;
                    $newAvg = ($oldStock + $qty) > 0
                        ? round((($oldStock * $oldAvg) + ($qty * $unitCostDecimal)) / ($oldStock + $qty), 2)
                        : $unitCostDecimal;
                    $product->update(['average_cost' => $newAvg]);

                    $this->stock->move(
                        $product,
                        $qty,
                        0,
                        'sales_return',
                        $return,
                        $return->return_number,
                        $unitCostDecimal,
                        $userId,
                        $return->reason,
                        $data['return_date'],
                    );
                }
            }

            // Update Sale returned_amount, due_amount & payment_status
            $creditDecimal = round($totalCreditMinor / 100, 2);
            $newReturned = round((float) ($sale->returned_amount ?? 0) + $creditDecimal, 2);
            $newDue = $refundMode === 'AR_CREDIT'
                ? max(0, round((float) $sale->due_amount - $creditDecimal, 2))
                : (float) $sale->due_amount;
            $newPayStatus = $newDue <= 0 ? 'paid' : ((float) $sale->paid_amount > 0 || $newReturned > 0 ? 'partial' : 'unpaid');

            $sale->update([
                'returned_amount' => $newReturned,
                'due_amount' => $newDue,
                'payment_status' => $newPayStatus,
            ]);

            // Double-Entry GL Credit Note Posting
            if ($totalCreditMinor > 0 || $totalCogsMinor > 0) {
                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'SALES_RETURN_CREDIT_NOTE',
                    postingDate: $data['return_date'],
                    idempotencyKey: "sales_return:{$return->id}:v1",
                    createdBy: $userId,
                )
                    ->source('sales_return', $return->id)
                    ->description("Sales return {$return->return_number} against {$sale->sale_number}: {$return->reason}")
                    ->auditSnapshot([
                        'return_number' => $return->return_number,
                        'sale_id' => $sale->id,
                        'customer_id' => $sale->customer_id,
                        'refund_mode' => $refundMode,
                        'total_credit_minor' => $totalCreditMinor,
                        'total_cogs_minor' => $totalCogsMinor,
                    ]);

                if ($subtotalMinor > 0) {
                    $builder->debit(SystemAccountTag::SALES_REVENUE, $subtotalMinor, null, null, "Sales revenue reversed ({$return->return_number})");
                }
                if ($taxMinor > 0) {
                    $builder->debit(SystemAccountTag::TAX_PAYABLE, $taxMinor, null, null, "Sales tax reversed ({$return->return_number})");
                }
                if ($discountMinor > 0) {
                    $builder->credit(SystemAccountTag::SALES_DISCOUNT, $discountMinor, null, null, "Sales discount reversed ({$return->return_number})");
                }

                if ($totalCreditMinor > 0) {
                    if ($refundMode === 'AR_CREDIT') {
                        $builder->credit(
                            SystemAccountTag::AR_CONTROL,
                            $totalCreditMinor,
                            SubledgerType::CUSTOMER,
                            $sale->customer_id,
                            "Customer credit note {$return->return_number}"
                        );
                    } elseif ($refundMode === 'CASH_REFUND') {
                        $builder->credit(SystemAccountTag::CASH_MAIN, $totalCreditMinor, null, null, "Cash refund for {$return->return_number}");
                    } else {
                        $builder->credit(SystemAccountTag::BANK_MAIN, $totalCreditMinor, null, null, "Bank refund for {$return->return_number}");
                    }
                }

                if ($totalCogsMinor > 0) {
                    $builder->debit(SystemAccountTag::INVENTORY_ASSET, $totalCogsMinor, null, null, "Inventory restocked ({$return->return_number})");
                    $builder->credit(SystemAccountTag::COGS_EXPENSE, $totalCogsMinor, null, null, "COGS reversed ({$return->return_number})");
                }

                $tx = $this->accounting->post($builder);
                $return->update(['gl_transaction_id' => $tx->id]);
            }

            return $return->fresh(['sale', 'customer', 'items.product', 'glTransaction.entries.account']);
        });
    }

    /**
     * Reverse a posted Sales Return (undoes restock, restores Sale counters, posts mirror GL reversal).
     */
    public function reverse(SalesReturn $return, string $reason, int $userId): SalesReturn
    {
        return DB::transaction(function () use ($return, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = SalesReturn::query()->with('items')->lockForUpdate()->findOrFail($return->id);

            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Sales return is already reversed.']);
            }

            $sale = Sale::query()->lockForUpdate()->findOrFail($locked->sale_id);
            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            foreach ($locked->items->sortBy('product_id') as $item) {
                $saleItem = SaleItem::query()->lockForUpdate()->findOrFail($item->sale_item_id);
                $qty = (float) $item->returned_qty;

                $saleItem->update([
                    'returned_qty' => max(0, round((float) ($saleItem->returned_qty ?? 0) - $qty, 3)),
                ]);

                if ($item->restock) {
                    $product = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                    $beforeQty = (float) $product->current_stock;
                    $beforeAvg = (float) $product->average_cost;
                    $unitCostDecimal = Money::fromMinor($item->unit_cost_minor)->toFloat();
                    $this->stock->move(
                        $product,
                        0,
                        $qty,
                        'sales_return_reversal',
                        $locked,
                        $locked->return_number,
                        $unitCostDecimal,
                        $userId,
                        $reason,
                        $reversalDate,
                    );
                    $afterQty = round($beforeQty - $qty, 3);
                    if ($afterQty > 0) {
                        $newAvg = max(0, round((($beforeQty * $beforeAvg) - ($qty * $unitCostDecimal)) / $afterQty, 2));
                        $product->update(['average_cost' => $newAvg]);
                    }
                }
            }

            $creditDecimal = round($locked->total_credit_minor / 100, 2);
            $restoredReturned = max(0, round((float) ($sale->returned_amount ?? 0) - $creditDecimal, 2));
            $restoredDue = $locked->refund_mode === 'AR_CREDIT'
                ? min((float) $sale->grand_total, round((float) $sale->due_amount + $creditDecimal, 2))
                : (float) $sale->due_amount;
            $payStatus = $restoredDue <= 0 ? 'paid' : ((float) $sale->paid_amount > 0 || $restoredReturned > 0 ? 'partial' : 'unpaid');

            $sale->update([
                'returned_amount' => $restoredReturned,
                'due_amount' => $restoredDue,
                'payment_status' => $payStatus,
            ]);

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

            return $locked->fresh(['sale', 'customer', 'items.product', 'glTransaction', 'reversalTransaction']);
        });
    }
}
