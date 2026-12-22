<?php

namespace App\Domain\Sales\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    Customer,
    Payment,
    Product,
    Sale,
    SaleItem,
    SalesOrder,
    SalesOrderItem,
    SalesQuotation,
};
use App\Services\{FinancialYearService, SaleService};
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesWorkflowService
{
    public function __construct(
        private readonly SaleService $saleService,
    ) {}

    /**
     * Sales Executive Dashboard: 6 KPIs, 5-Stage O2C Pipeline, Top Customers, Top Products, Recent Activity.
     */
    public function dashboard(): array
    {
        $completedSales = Sale::where('status', 'completed')->get(['id', 'customer_id', 'grand_total', 'returned_amount', 'paid_amount', 'due_amount', 'payment_status']);
        $totalRevenueMinor = Money::fromDecimal((float) $completedSales->sum(fn ($s) => max(0, (float) $s->grand_total - (float) ($s->returned_amount ?? 0))))->minor;
        $openArMinor = Money::fromDecimal((float) $completedSales->sum('due_amount'))->minor;
        $openArCount = $completedSales->where('due_amount', '>', 0)->count();

        $cogsRow = SaleItem::whereHas('sale', fn ($q) => $q->where('status', 'completed'))
            ->selectRaw('COALESCE(SUM((CASE WHEN (quantity - COALESCE(returned_qty, 0)) > 0 THEN (quantity - COALESCE(returned_qty, 0)) ELSE 0 END) * unit_cost), 0) as total_cogs, COALESCE(SUM(line_total), 0) as total_net')
            ->first();
        $totalCogsMinor = Money::fromDecimal((float) ($cogsRow->total_cogs ?? 0))->minor;
        $grossProfitMinor = $totalRevenueMinor - $totalCogsMinor;
        $grossMarginPct = $totalRevenueMinor > 0 ? round(($grossProfitMinor / $totalRevenueMinor) * 100, 1) : 0.0;

        $activeQuotes = SalesQuotation::whereIn('status', ['DRAFT', 'SENT', 'ACCEPTED'])->get(['id', 'grand_total_minor']);
        $openOrders = SalesOrder::whereIn('status', ['DRAFT', 'CONFIRMED', 'PARTIALLY_INVOICED'])->get(['id', 'grand_total_minor']);

        $collectionsMinor = Money::fromDecimal(
            (float) Payment::where('payment_type', 'customer_payment')
                ->where('is_reversed', false)
                ->sum('amount')
        )->minor;

        // Top Customers by Revenue
        $topCustomers = Sale::with('customer:id,name,phone')
            ->where('status', 'completed')
            ->selectRaw('customer_id, COUNT(*) as invoice_count, COALESCE(SUM(grand_total), 0) as revenue, COALESCE(SUM(due_amount), 0) as open_ar')
            ->groupBy('customer_id')
            ->orderByDesc('revenue')
            ->limit(6)
            ->get()
            ->map(fn ($r) => [
                'customer_id' => $r->customer_id,
                'customer_name' => $r->customer?->name ?? 'Customer #'.$r->customer_id,
                'invoice_count' => (int) $r->invoice_count,
                'revenue_minor' => Money::fromDecimal((float) $r->revenue)->minor,
                'open_ar_minor' => Money::fromDecimal((float) $r->open_ar)->minor,
            ])
            ->values();

        // Top Selling Products by Revenue & Margin
        $topProducts = SaleItem::with('product:id,sku,name,unit')
            ->whereHas('sale', fn ($q) => $q->where('status', 'completed'))
            ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as qty_sold, COALESCE(SUM(line_total), 0) as revenue, COALESCE(SUM(quantity * unit_cost), 0) as cogs')
            ->groupBy('product_id')
            ->orderByDesc('revenue')
            ->limit(6)
            ->get()
            ->map(function ($r) {
                $rev = Money::fromDecimal((float) $r->revenue)->minor;
                $cogs = Money::fromDecimal((float) $r->cogs)->minor;

                return [
                    'product_id' => $r->product_id,
                    'sku' => $r->product?->sku ?? '-',
                    'name' => $r->product?->name ?? 'Product #'.$r->product_id,
                    'unit' => $r->product?->unit ?? 'pcs',
                    'qty_sold' => round((float) $r->qty_sold, 2),
                    'revenue_minor' => $rev,
                    'profit_minor' => $rev - $cogs,
                ];
            })
            ->values();

        $recentOrders = SalesOrder::with(['customer:id,name', 'salesperson:id,name'])
            ->withCount('items')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        $recentInvoices = Sale::with('customer:id,name')
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'sale_number', 'sale_date', 'customer_id', 'grand_total', 'due_amount', 'payment_status', 'status']);

        return [
            'kpis' => [
                'total_revenue_minor' => $totalRevenueMinor,
                'gross_profit_minor' => $grossProfitMinor,
                'gross_margin_pct' => $grossMarginPct,
                'open_ar_minor' => $openArMinor,
                'open_ar_count' => $openArCount,
                'active_quotes_count' => $activeQuotes->count(),
                'active_quotes_minor' => (int) $activeQuotes->sum('grand_total_minor'),
                'open_orders_count' => $openOrders->count(),
                'open_orders_minor' => (int) $openOrders->sum('grand_total_minor'),
                'collections_minor' => $collectionsMinor,
            ],
            'pipeline' => [
                ['stage' => 'Sales Quotations', 'count' => SalesQuotation::count(), 'open' => $activeQuotes->count()],
                ['stage' => 'Sales Orders', 'count' => SalesOrder::count(), 'open' => $openOrders->count()],
                ['stage' => 'Sales Invoices', 'count' => $completedSales->count(), 'open' => $openArCount],
                ['stage' => 'Partial Receipts', 'count' => $completedSales->where('payment_status', 'partial')->count(), 'open' => $completedSales->where('payment_status', 'partial')->count()],
                ['stage' => 'Fully Settled', 'count' => $completedSales->where('payment_status', 'paid')->count(), 'open' => 0],
            ],
            'top_customers' => $topCustomers,
            'top_products' => $topProducts,
            'recent_orders' => $recentOrders,
            'recent_invoices' => $recentInvoices,
        ];
    }

    // -------------------------------------------------------------------------
    // Sales Quotations (Proposals / Estimates)
    // -------------------------------------------------------------------------

    public function listQuotations(array $filters = []): array
    {
        $q = SalesQuotation::with([
            'customer:id,name,phone',
            'salesperson:id,employee_code,name',
            'convertedSalesOrder:id,order_number',
            'convertedSale:id,sale_number',
            'items.product:id,sku,name,unit,current_stock',
        ])->orderByDesc('id');

        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(function ($sub) use ($s) {
                $sub->where('quotation_number', 'like', "%{$s}%")
                    ->orWhere('reference_no', 'like', "%{$s}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%"));
            });
        }

        $items = $q->limit(200)->get();

        return [
            'kpis' => [
                'total_count' => SalesQuotation::count(),
                'active_count' => SalesQuotation::whereIn('status', ['DRAFT', 'SENT', 'ACCEPTED'])->count(),
                'converted_count' => SalesQuotation::where('status', 'CONVERTED')->count(),
                'pipeline_value_minor' => (int) SalesQuotation::whereIn('status', ['DRAFT', 'SENT', 'ACCEPTED'])->sum('grand_total_minor'),
            ],
            'quotations' => $items,
        ];
    }

    public function createQuotation(array $data, int $userId): SalesQuotation
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            Customer::findOrFail($data['customer_id']);

            [$prepared, $subtotalMinor, $headerDiscountMinor, $taxMinor, $grandTotalMinor] = $this->prepareDocumentLines($data);

            $quote = SalesQuotation::create([
                'quotation_number' => Numbers::next('SQ', $data['quotation_date']),
                'customer_id' => $data['customer_id'],
                'salesperson_employee_id' => $data['salesperson_employee_id'] ?? null,
                'quotation_date' => $data['quotation_date'],
                'valid_until' => $data['valid_until'] ?? null,
                'status' => ! empty($data['send_now']) ? 'SENT' : 'DRAFT',
                'payment_terms' => $data['payment_terms'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'subtotal_minor' => $subtotalMinor,
                'discount_minor' => $headerDiscountMinor,
                'tax_minor' => $taxMinor,
                'grand_total_minor' => $grandTotalMinor,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $line) {
                $quote->items()->create([
                    'product_id' => $line['product']->id,
                    'description' => $line['description'] ?? $line['product']->name,
                    'quantity' => $line['quantity'],
                    'unit_price_minor' => $line['unit_price_minor'],
                    'discount_minor' => $line['discount_minor'],
                    'line_total_minor' => $line['line_total_minor'],
                ]);
            }

            return $quote->fresh(['customer', 'salesperson', 'items.product']);
        });
    }

    public function transitionQuotation(SalesQuotation $quote, string $action): SalesQuotation
    {
        $action = strtolower(trim($action));
        if ($quote->status === 'CONVERTED') {
            throw ValidationException::withMessages(['status' => 'Converted quotations cannot change status.']);
        }

        $next = match ($action) {
            'send' => 'SENT',
            'accept' => 'ACCEPTED',
            'reject' => 'REJECTED',
            'expire' => 'EXPIRED',
            default => throw ValidationException::withMessages(['action' => 'Unsupported quotation action.']),
        };

        $quote->update(['status' => $next]);

        return $quote->fresh(['customer', 'salesperson', 'items.product']);
    }

    public function convertQuotationToOrder(SalesQuotation $quote, array $data, int $userId): SalesOrder
    {
        return DB::transaction(function () use ($quote, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = SalesQuotation::query()->with('items')->lockForUpdate()->findOrFail($quote->id);

            if (in_array($locked->status, ['CONVERTED', 'REJECTED', 'EXPIRED'], true)) {
                throw ValidationException::withMessages(['status' => "Quotation in status {$locked->status} cannot be converted."]);
            }

            $orderDate = $data['order_date'] ?? now()->toDateString();
            $order = SalesOrder::create([
                'order_number' => Numbers::next('SO', $orderDate),
                'customer_id' => $locked->customer_id,
                'sales_quotation_id' => $locked->id,
                'salesperson_employee_id' => $locked->salesperson_employee_id,
                'order_date' => $orderDate,
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? $locked->customer?->address,
                'payment_terms' => $locked->payment_terms,
                'status' => ! empty($data['auto_confirm']) ? 'CONFIRMED' : 'DRAFT',
                'subtotal_minor' => $locked->subtotal_minor,
                'discount_minor' => $locked->discount_minor,
                'tax_minor' => $locked->tax_minor,
                'grand_total_minor' => $locked->grand_total_minor,
                'notes' => $data['notes'] ?? $locked->notes,
                'created_by' => $userId,
                'confirmed_by' => ! empty($data['auto_confirm']) ? $userId : null,
                'confirmed_at' => ! empty($data['auto_confirm']) ? now() : null,
            ]);

            foreach ($locked->items as $item) {
                $order->items()->create([
                    'product_id' => $item->product_id,
                    'ordered_qty' => $item->quantity,
                    'invoiced_qty' => 0,
                    'unit_price_minor' => $item->unit_price_minor,
                    'discount_minor' => $item->discount_minor,
                    'line_total_minor' => $item->line_total_minor,
                ]);
            }

            $locked->update([
                'status' => 'CONVERTED',
                'converted_sales_order_id' => $order->id,
            ]);

            return $order->fresh(['customer', 'quotation', 'salesperson', 'items.product']);
        });
    }

    public function convertQuotationToInvoice(SalesQuotation $quote, array $data, int $userId): Sale
    {
        return DB::transaction(function () use ($quote, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = SalesQuotation::query()->with('items')->lockForUpdate()->findOrFail($quote->id);

            if (in_array($locked->status, ['CONVERTED', 'REJECTED', 'EXPIRED'], true)) {
                throw ValidationException::withMessages(['status' => "Quotation in status {$locked->status} cannot be invoiced."]);
            }

            $saleDate = $data['sale_date'] ?? now()->toDateString();
            $salePayload = [
                'customer_id' => $locked->customer_id,
                'sales_quotation_id' => $locked->id,
                'sale_date' => $saleDate,
                'discount' => round($locked->discount_minor / 100, 2),
                'tax' => round($locked->tax_minor / 100, 2),
                'paid_amount' => round((float) ($data['paid_amount'] ?? 0), 2),
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'notes' => $data['notes'] ?? "Converted from quotation {$locked->quotation_number}",
                'items' => $locked->items->map(fn ($i) => [
                    'product_id' => $i->product_id,
                    'quantity' => (float) $i->quantity,
                    'unit_price' => round($i->unit_price_minor / 100, 2),
                    'discount' => round($i->discount_minor / 100, 2),
                ])->all(),
            ];

            $sale = $this->saleService->create($salePayload, $userId);

            $locked->update([
                'status' => 'CONVERTED',
                'converted_sale_id' => $sale->id,
            ]);

            return $sale;
        });
    }

    // -------------------------------------------------------------------------
    // Sales Orders & Fulfillment -> Sales Invoice
    // -------------------------------------------------------------------------

    public function listOrders(array $filters = []): array
    {
        $q = SalesOrder::with([
            'customer:id,name,phone,address',
            'quotation:id,quotation_number',
            'salesperson:id,employee_code,name',
            'items.product:id,sku,name,unit,current_stock',
            'sales:id,sales_order_id,sale_number,sale_date,grand_total,payment_status,status',
        ])->orderByDesc('id');

        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(function ($sub) use ($s) {
                $sub->where('order_number', 'like', "%{$s}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%"));
            });
        }

        $orders = $q->limit(200)->get();

        return [
            'kpis' => [
                'total_orders' => SalesOrder::count(),
                'open_orders' => SalesOrder::whereIn('status', ['DRAFT', 'CONFIRMED', 'PARTIALLY_INVOICED'])->count(),
                'invoiced_orders' => SalesOrder::where('status', 'INVOICED')->count(),
                'open_order_value_minor' => (int) SalesOrder::whereIn('status', ['DRAFT', 'CONFIRMED', 'PARTIALLY_INVOICED'])->sum('grand_total_minor'),
            ],
            'orders' => $orders,
        ];
    }

    public function createOrder(array $data, int $userId): SalesOrder
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $customer = Customer::findOrFail($data['customer_id']);

            [$prepared, $subtotalMinor, $headerDiscountMinor, $taxMinor, $grandTotalMinor] = $this->prepareDocumentLines($data);
            $autoConfirm = ! empty($data['auto_confirm']);

            $order = SalesOrder::create([
                'order_number' => Numbers::next('SO', $data['order_date']),
                'customer_id' => $customer->id,
                'salesperson_employee_id' => $data['salesperson_employee_id'] ?? null,
                'order_date' => $data['order_date'],
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? $customer->address,
                'payment_terms' => $data['payment_terms'] ?? null,
                'status' => $autoConfirm ? 'CONFIRMED' : 'DRAFT',
                'subtotal_minor' => $subtotalMinor,
                'discount_minor' => $headerDiscountMinor,
                'tax_minor' => $taxMinor,
                'grand_total_minor' => $grandTotalMinor,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
                'confirmed_by' => $autoConfirm ? $userId : null,
                'confirmed_at' => $autoConfirm ? now() : null,
            ]);

            foreach ($prepared as $line) {
                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'ordered_qty' => $line['quantity'],
                    'invoiced_qty' => 0,
                    'unit_price_minor' => $line['unit_price_minor'],
                    'discount_minor' => $line['discount_minor'],
                    'line_total_minor' => $line['line_total_minor'],
                ]);
            }

            return $order->fresh(['customer', 'salesperson', 'items.product']);
        });
    }

    public function confirmOrder(SalesOrder $order, int $userId): SalesOrder
    {
        if ($order->status !== 'DRAFT') {
            throw ValidationException::withMessages(['status' => 'Only DRAFT sales orders can be confirmed.']);
        }

        $order->update([
            'status' => 'CONFIRMED',
            'confirmed_by' => $userId,
            'confirmed_at' => now(),
        ]);

        return $order->fresh(['customer', 'salesperson', 'items.product']);
    }

    public function cancelOrder(SalesOrder $order): SalesOrder
    {
        if (! in_array($order->status, ['DRAFT', 'CONFIRMED'], true)) {
            throw ValidationException::withMessages(['status' => 'Cannot cancel a sales order that already has posted invoices.']);
        }

        $order->update(['status' => 'CANCELLED']);

        return $order->fresh(['customer', 'salesperson', 'items.product']);
    }

    /**
     * Convert remaining (or partial) Sales Order quantities into a posted Sales Invoice via SaleService (full stock + GL!).
     */
    public function invoiceOrder(SalesOrder $order, array $data, int $userId): Sale
    {
        return DB::transaction(function () use ($order, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $locked = SalesOrder::query()->with('items')->lockForUpdate()->findOrFail($order->id);

            if (! in_array($locked->status, ['CONFIRMED', 'PARTIALLY_INVOICED'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Sales order must be CONFIRMED or PARTIALLY_INVOICED to generate an invoice.',
                ]);
            }

            $orderItems = SalesOrderItem::query()
                ->where('sales_order_id', $locked->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $requested = ! empty($data['items'])
                ? collect($data['items'])
                : $orderItems->map(fn (SalesOrderItem $i) => [
                    'sales_order_item_id' => $i->id,
                    'invoice_qty' => round((float) $i->ordered_qty - (float) $i->invoiced_qty, 3),
                ])->filter(fn ($r) => $r['invoice_qty'] > 0)->values();

            $saleItems = [];
            $toUpdate = [];
            $invoicingSubtotalMinor = 0;

            foreach ($requested as $index => $row) {
                /** @var SalesOrderItem|null $soItem */
                $soItem = $orderItems->get($row['sales_order_item_id']);
                if (! $soItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.sales_order_item_id" => 'Order item does not belong to this sales order.',
                    ]);
                }

                $qty = round((float) $row['invoice_qty'], 3);
                $remaining = round((float) $soItem->ordered_qty - (float) $soItem->invoiced_qty, 3);
                if ($qty <= 0 || $qty > $remaining) {
                    throw ValidationException::withMessages([
                        "items.{$index}.invoice_qty" => "Invoice quantity ({$qty}) exceeds remaining order quantity ({$remaining}).",
                    ]);
                }

                // Pro-rate item discount cleanly by qty ratio
                $ratio = $soItem->ordered_qty > 0 ? ($qty / (float) $soItem->ordered_qty) : 0;
                $lineDiscountMinor = (int) round($soItem->discount_minor * $ratio);
                $lineGrossMinor = Money::multiplyQuantityByUnitMinor($qty, $soItem->unit_price_minor)->minor;
                $invoicingSubtotalMinor += ($lineGrossMinor - $lineDiscountMinor);

                $saleItems[] = [
                    'product_id' => $soItem->product_id,
                    'quantity' => $qty,
                    'unit_price' => round($soItem->unit_price_minor / 100, 2),
                    'discount' => round($lineDiscountMinor / 100, 2),
                ];
                $toUpdate[] = ['item' => $soItem, 'qty' => $qty];
            }

            if (empty($saleItems)) {
                throw ValidationException::withMessages(['items' => 'No remaining quantities available to invoice on this order.']);
            }

            // Pro-rate header discount & tax when partially invoicing
            $orderRatio = $locked->subtotal_minor > 0 ? min(1.0, $invoicingSubtotalMinor / $locked->subtotal_minor) : 1.0;
            $headerDiscount = isset($data['discount'])
                ? round((float) $data['discount'], 2)
                : round(($locked->discount_minor * $orderRatio) / 100, 2);
            $tax = isset($data['tax'])
                ? round((float) $data['tax'], 2)
                : round(($locked->tax_minor * $orderRatio) / 100, 2);

            $sale = $this->saleService->create([
                'customer_id' => $locked->customer_id,
                'sales_order_id' => $locked->id,
                'sales_quotation_id' => $locked->sales_quotation_id,
                'sale_date' => $data['sale_date'] ?? now()->toDateString(),
                'discount' => $headerDiscount,
                'tax' => $tax,
                'paid_amount' => round((float) ($data['paid_amount'] ?? 0), 2),
                'payment_method' => $data['payment_method'] ?? 'bank_transfer',
                'notes' => $data['notes'] ?? "Invoiced from sales order {$locked->order_number}",
                'items' => $saleItems,
            ], $userId);

            foreach ($toUpdate as $entry) {
                $entry['item']->update([
                    'invoiced_qty' => round((float) $entry['item']->invoiced_qty + $entry['qty'], 3),
                ]);
            }

            $allInvoiced = $locked->items()->get()->every(
                fn (SalesOrderItem $i) => round((float) $i->invoiced_qty, 3) >= round((float) $i->ordered_qty, 3)
            );
            $locked->update([
                'status' => $allInvoiced ? 'INVOICED' : 'PARTIALLY_INVOICED',
            ]);

            return $sale;
        });
    }

    /**
     * Shared integer minor-unit math for quotations and sales orders.
     */
    private function prepareDocumentLines(array $data): array
    {
        $products = Product::whereIn('id', collect($data['items'])->pluck('product_id')->unique()->values())
            ->get()
            ->keyBy('id');

        $prepared = [];
        $subtotalMinor = 0;

        foreach ($data['items'] as $index => $row) {
            $product = $products->get($row['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(["items.{$index}.product_id" => 'Selected product was not found.']);
            }
            $qty = round((float) $row['quantity'], 3);
            $unitPriceMinor = Money::fromDecimal((float) $row['unit_price'])->minor;
            $grossMinor = Money::multiplyQuantityByUnitMinor($qty, $unitPriceMinor)->minor;
            $discountMinor = Money::fromDecimal((float) ($row['discount'] ?? 0))->minor;
            if ($discountMinor > $grossMinor) {
                throw ValidationException::withMessages(["items.{$index}.discount" => 'Item discount cannot exceed line gross value.']);
            }
            $lineTotalMinor = $grossMinor - $discountMinor;
            $subtotalMinor += $lineTotalMinor;

            $prepared[] = [
                'product' => $product,
                'description' => $row['description'] ?? $product->name,
                'quantity' => $qty,
                'unit_price_minor' => $unitPriceMinor,
                'discount_minor' => $discountMinor,
                'line_total_minor' => $lineTotalMinor,
            ];
        }

        $headerDiscountMinor = Money::fromDecimal((float) ($data['discount'] ?? 0))->minor;
        if ($headerDiscountMinor > $subtotalMinor) {
            throw ValidationException::withMessages(['discount' => 'Header discount cannot exceed subtotal.']);
        }
        $taxMinor = Money::fromDecimal((float) ($data['tax'] ?? 0))->minor;
        $grandTotalMinor = $subtotalMinor - $headerDiscountMinor + $taxMinor;

        return [$prepared, $subtotalMinor, $headerDiscountMinor, $taxMinor, $grandTotalMinor];
    }
}
