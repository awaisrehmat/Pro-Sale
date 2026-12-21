<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    MaterialIssuance,
    MaterialIssuanceReturn,
    Product,
    PurchaseOrder,
    PurchaseOrderItem,
    PurchaseRequisition,
    PurchaseReturn,
    ReceivingOrder,
    Supplier,
    VendorInvoice,
    VendorInvoiceItem,
    VendorQuotation,
};
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class ProcurementReportService
{
    public function catalog(): array
    {
        return [
            // Sourcing
            [
                'key' => 'requisition-tracking',
                'category' => 'Sourcing',
                'title' => 'Demand & Purchase Requisition Tracking',
                'subtitle' => 'End-to-end requisition pipeline across departments, priorities, and budgets.',
                'filters' => ['date_from', 'date_to', 'department_id', 'status', 'search'],
            ],
            [
                'key' => 'comparative-quotations',
                'category' => 'Sourcing',
                'title' => 'Vendor Quotations & L1 Bid Log',
                'subtitle' => 'Supplier bidding history, delivery lead times, net quote values, and award status.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'status', 'search'],
            ],
            [
                'key' => 'supplier-spend-summary',
                'category' => 'Sourcing',
                'title' => 'Supplier Spend & Procurement Scorecard',
                'subtitle' => 'Consolidated vendor ordering, invoicing, debit notes, payments, and open AP.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'search'],
            ],
            // Purchasing
            [
                'key' => 'purchase-order-register',
                'category' => 'Purchasing',
                'title' => 'Purchase Order Register',
                'subtitle' => 'Complete purchase order log with fulfillment percentage and commitment values.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'status', 'search'],
            ],
            [
                'key' => 'pending-deliveries',
                'category' => 'Purchasing',
                'title' => 'Pending PO Deliveries & Backorders',
                'subtitle' => 'Open ordered quantities awaiting store receipt across approved purchase orders.',
                'filters' => ['supplier_id', 'product_id', 'search'],
            ],
            [
                'key' => 'grn-open-grni-aging',
                'category' => 'Purchasing',
                'title' => 'Goods Receipts (GRN) & Open GRNI Aging',
                'subtitle' => 'Received goods register tracking uninvoiced GRNI clearing exposure by age bucket.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'status', 'search'],
            ],
            // Payables
            [
                'key' => 'vendor-ap-aging',
                'category' => 'Payables',
                'title' => 'Vendor Invoices & Unpaid AP Aging',
                'subtitle' => '3-way matched vendor bills with paid, returned, and overdue balance aging buckets.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'status', 'search'],
            ],
            [
                'key' => 'purchase-price-variance',
                'category' => 'Payables',
                'title' => 'Purchase Price Variance (PPV) Analysis',
                'subtitle' => 'Line-level variance between PO/GRN cost and verified vendor invoice unit prices.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'product_id', 'search'],
            ],
            [
                'key' => 'purchase-returns-ledger',
                'category' => 'Payables',
                'title' => 'Purchase Returns & Vendor Debit Notes',
                'subtitle' => 'Audit ledger of GRN clearing returns and vendor invoice debit notes.',
                'filters' => ['date_from', 'date_to', 'supplier_id', 'status', 'search'],
            ],
            // Inventory
            [
                'key' => 'material-issuances-ledger',
                'category' => 'Inventory',
                'title' => 'Store Material Issuances & Consumption',
                'subtitle' => 'Departmental and employee store consumption net of unused material returns.',
                'filters' => ['date_from', 'date_to', 'department_id', 'status', 'search'],
            ],
            [
                'key' => 'material-returns-ledger',
                'category' => 'Inventory',
                'title' => 'Store Material Issuance Returns',
                'subtitle' => 'Unused materials restocked back into inventory with GL credit vouchers.',
                'filters' => ['date_from', 'date_to', 'department_id', 'search'],
            ],
            [
                'key' => 'inventory-valuation-reorder',
                'category' => 'Inventory',
                'title' => 'Inventory Valuation & Low-Stock Reorder Sheet',
                'subtitle' => 'Weighted-average stock valuation and actionable reorder deficit watchlist.',
                'filters' => ['category_id', 'status', 'search'],
            ],
        ];
    }

    public function generate(string $reportKey, array $filters = []): array
    {
        $def = collect($this->catalog())->firstWhere('key', $reportKey);
        if (! $def) {
            throw ValidationException::withMessages(['report' => "Unknown procurement report: {$reportKey}."]);
        }

        $result = match ($reportKey) {
            'requisition-tracking' => $this->requisitionTracking($filters),
            'comparative-quotations' => $this->comparativeQuotations($filters),
            'supplier-spend-summary' => $this->supplierSpendSummary($filters),
            'purchase-order-register' => $this->purchaseOrderRegister($filters),
            'pending-deliveries' => $this->pendingDeliveries($filters),
            'grn-open-grni-aging' => $this->grnOpenGrniAging($filters),
            'vendor-ap-aging' => $this->vendorApAging($filters),
            'purchase-price-variance' => $this->purchasePriceVariance($filters),
            'purchase-returns-ledger' => $this->purchaseReturnsLedger($filters),
            'material-issuances-ledger' => $this->materialIssuancesLedger($filters),
            'material-returns-ledger' => $this->materialReturnsLedger($filters),
            'inventory-valuation-reorder' => $this->inventoryValuationReorder($filters),
        };

        return [
            'report' => [
                'key' => $def['key'],
                'category' => $def['category'],
                'title' => $def['title'],
                'subtitle' => $def['subtitle'],
                'generated_at' => now()->toDateTimeString(),
            ],
            'summary' => $result['summary'],
            'columns' => $result['columns'],
            'rows' => $result['rows'],
        ];
    }

    /**
     * Formula-safe CSV export with UTF-8 BOM and spreadsheet injection neutralization.
     */
    public function toCsv(array $payload): string
    {
        $columns = $payload['columns'] ?? [];
        $rows = $payload['rows'] ?? [];

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, array_map(fn ($c) => $this->safeCsvCell($c['label'] ?? $c['key']), $columns));

        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $col) {
                $val = $row[$col['key']] ?? '';
                if (($col['format'] ?? null) === 'money' && is_numeric($val)) {
                    $val = number_format((float) $val, 2, '.', '');
                }
                $line[] = $this->safeCsvCell($val);
            }
            fputcsv($out, $line);
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return (string) $csv;
    }

    private function safeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            // Preserve negative numbers while neutralizing formula injection
            if (! ($str[0] === '-' && is_numeric($str))) {
                $str = "'".$str;
            }
        }

        return $str;
    }

    private function minorToDecimal(int $minor): float
    {
        return round($minor / 100, 2);
    }

    // -------------------------------------------------------------------------
    // 1. Demand & Purchase Requisition Tracking
    // -------------------------------------------------------------------------
    private function requisitionTracking(array $filters): array
    {
        $q = PurchaseRequisition::with(['department:id,name', 'requester:id,name,employee_code'])
            ->withCount(['items', 'quotations'])
            ->orderByDesc('requisition_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('requisition_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('requisition_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['department_id'])) {
            $q->where('department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('requisition_number', 'like', "%{$s}%")->orWhere('justification', 'like', "%{$s}%"));
        }

        $items = $q->limit(500)->get();
        $rows = $items->map(fn ($r) => [
            'requisition_number' => $r->requisition_number,
            'requisition_date' => $r->requisition_date?->toDateString() ?? '-',
            'requisition_type' => $r->requisition_type,
            'department' => $r->department?->name ?? 'General',
            'requester' => $r->requester ? "{$r->requester->name} ({$r->requester->employee_code})" : '-',
            'priority' => $r->priority,
            'items_count' => (int) $r->items_count,
            'quotes_count' => (int) $r->quotations_count,
            'estimated_total' => $this->minorToDecimal($r->estimated_total_minor),
            'status' => $r->status,
        ])->values()->all();

        $totalEst = $this->minorToDecimal((int) $items->sum('estimated_total_minor'));
        $approvedCount = $items->whereIn('status', ['APPROVED', 'CONVERTED'])->count();
        $pendingCount = $items->whereIn('status', ['DRAFT', 'SUBMITTED', 'HOD_APPROVED'])->count();

        return [
            'summary' => [
                ['label' => 'Total Requisitions', 'value' => $items->count(), 'format' => 'number'],
                ['label' => 'Pending Approval', 'value' => $pendingCount, 'format' => 'number'],
                ['label' => 'Approved / Converted', 'value' => $approvedCount, 'format' => 'number'],
                ['label' => 'Est. Demand Value', 'value' => $totalEst, 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'requisition_number', 'label' => 'PR #'],
                ['key' => 'requisition_date', 'label' => 'Date'],
                ['key' => 'requisition_type', 'label' => 'Type'],
                ['key' => 'department', 'label' => 'Department'],
                ['key' => 'requester', 'label' => 'Requester'],
                ['key' => 'priority', 'label' => 'Priority'],
                ['key' => 'items_count', 'label' => 'Lines', 'align' => 'right'],
                ['key' => 'quotes_count', 'label' => 'Quotes', 'align' => 'right'],
                ['key' => 'estimated_total', 'label' => 'Est. Budget', 'format' => 'money', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 2. Vendor Quotations & L1 Bid Log
    // -------------------------------------------------------------------------
    private function comparativeQuotations(array $filters): array
    {
        $q = VendorQuotation::with(['requisition:id,requisition_number', 'supplier:id,name'])
            ->orderByDesc('quotation_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('quotation_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('quotation_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['supplier_id'])) {
            $q->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('quotation_number', 'like', "%{$s}%")
                ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $rows = $items->map(fn ($v) => [
            'quotation_number' => $v->quotation_number,
            'quotation_date' => $v->quotation_date?->toDateString() ?? '-',
            'requisition_number' => $v->requisition?->requisition_number ?? '-',
            'supplier' => $v->supplier?->name ?? '-',
            'delivery_days' => $v->delivery_days ?? 0,
            'payment_terms' => $v->payment_terms ?: 'Standard',
            'subtotal' => $this->minorToDecimal($v->subtotal_minor),
            'discount' => $this->minorToDecimal($v->discount_minor),
            'tax' => $this->minorToDecimal($v->tax_minor),
            'total' => $this->minorToDecimal($v->total_minor),
            'status' => $v->status,
        ])->values()->all();

        $awardedMinor = (int) $items->where('status', 'AWARDED')->sum('total_minor');

        return [
            'summary' => [
                ['label' => 'Total Quotations', 'value' => $items->count(), 'format' => 'number'],
                ['label' => 'Awarded Quotes', 'value' => $items->where('status', 'AWARDED')->count(), 'format' => 'number'],
                ['label' => 'Awarded Value', 'value' => $this->minorToDecimal($awardedMinor), 'format' => 'money'],
                ['label' => 'Avg Lead Days', 'value' => round((float) ($items->avg('delivery_days') ?? 0), 1), 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'quotation_number', 'label' => 'Quote #'],
                ['key' => 'quotation_date', 'label' => 'Date'],
                ['key' => 'requisition_number', 'label' => 'PR #'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'delivery_days', 'label' => 'Lead Days', 'align' => 'right'],
                ['key' => 'payment_terms', 'label' => 'Payment Terms'],
                ['key' => 'discount', 'label' => 'Discount', 'format' => 'money', 'align' => 'right'],
                ['key' => 'total', 'label' => 'Net Bid', 'format' => 'money', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 3. Supplier Spend & Procurement Scorecard
    // -------------------------------------------------------------------------
    private function supplierSpendSummary(array $filters): array
    {
        $sq = Supplier::query()->orderBy('name');
        if (! empty($filters['supplier_id'])) {
            $sq->where('id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $sq->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
        }
        $suppliers = $sq->get();

        $poQuery = PurchaseOrder::where('status', '!=', 'CANCELLED');
        $invQuery = VendorInvoice::where('status', 'POSTED');
        $retQuery = PurchaseReturn::where('status', 'POSTED');

        if (! empty($filters['date_from'])) {
            $poQuery->whereDate('order_date', '>=', $filters['date_from']);
            $invQuery->whereDate('invoice_date', '>=', $filters['date_from']);
            $retQuery->whereDate('return_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $poQuery->whereDate('order_date', '<=', $filters['date_to']);
            $invQuery->whereDate('invoice_date', '<=', $filters['date_to']);
            $retQuery->whereDate('return_date', '<=', $filters['date_to']);
        }

        $poBySup = $poQuery->selectRaw('supplier_id, COUNT(*) as cnt, COALESCE(SUM(total_minor), 0) as total_minor')
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');
        $invBySup = $invQuery->selectRaw('supplier_id, COUNT(*) as cnt, COALESCE(SUM(grand_total_minor), 0) as billed_minor, COALESCE(SUM(paid_minor), 0) as paid_minor, COALESCE(SUM(due_minor), 0) as due_minor')
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');
        $retBySup = $retQuery->selectRaw('supplier_id, COALESCE(SUM(total_return_minor), 0) as ret_minor')
            ->groupBy('supplier_id')->get()->keyBy('supplier_id');

        $rows = [];
        $totOrdered = 0;
        $totBilled = 0;
        $totPaid = 0;
        $totDue = 0;

        foreach ($suppliers as $sup) {
            $po = $poBySup->get($sup->id);
            $inv = $invBySup->get($sup->id);
            $ret = $retBySup->get($sup->id);

            $ordered = (int) ($po->total_minor ?? 0);
            $billed = (int) ($inv->billed_minor ?? 0);
            $paid = (int) ($inv->paid_minor ?? 0);
            $due = (int) ($inv->due_minor ?? 0);
            $returned = (int) ($ret->ret_minor ?? 0);

            if ($ordered === 0 && $billed === 0 && $returned === 0 && empty($filters['supplier_id'])) {
                continue;
            }

            $totOrdered += $ordered;
            $totBilled += $billed;
            $totPaid += $paid;
            $totDue += $due;

            $rows[] = [
                'supplier_name' => $sup->name,
                'phone' => $sup->phone ?: '-',
                'po_count' => (int) ($po->cnt ?? 0),
                'ordered_total' => $this->minorToDecimal($ordered),
                'invoiced_total' => $this->minorToDecimal($billed),
                'returns_total' => $this->minorToDecimal($returned),
                'paid_total' => $this->minorToDecimal($paid),
                'ap_due' => $this->minorToDecimal($due),
            ];
        }

        usort($rows, fn ($a, $b) => $b['ordered_total'] <=> $a['ordered_total']);

        return [
            'summary' => [
                ['label' => 'Active Suppliers', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total PO Spend', 'value' => $this->minorToDecimal($totOrdered), 'format' => 'money'],
                ['label' => 'Total Invoiced', 'value' => $this->minorToDecimal($totBilled), 'format' => 'money'],
                ['label' => 'Open AP Balance', 'value' => $this->minorToDecimal($totDue), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'supplier_name', 'label' => 'Supplier'],
                ['key' => 'phone', 'label' => 'Phone'],
                ['key' => 'po_count', 'label' => 'POs', 'align' => 'right'],
                ['key' => 'ordered_total', 'label' => 'Ordered Value', 'format' => 'money', 'align' => 'right'],
                ['key' => 'invoiced_total', 'label' => 'Invoiced', 'format' => 'money', 'align' => 'right'],
                ['key' => 'returns_total', 'label' => 'Debit Notes', 'format' => 'money', 'align' => 'right'],
                ['key' => 'paid_total', 'label' => 'Paid', 'format' => 'money', 'align' => 'right'],
                ['key' => 'ap_due', 'label' => 'Open AP Due', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 4. Purchase Order Register
    // -------------------------------------------------------------------------
    private function purchaseOrderRegister(array $filters): array
    {
        $q = PurchaseOrder::with(['supplier:id,name', 'requisition:id,requisition_number', 'items'])
            ->orderByDesc('order_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('order_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('order_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['supplier_id'])) {
            $q->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('po_number', 'like', "%{$s}%")
                ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $rows = $items->map(function (PurchaseOrder $po) {
            $ord = (float) $po->items->sum('ordered_qty');
            $rec = (float) $po->items->sum('received_qty');
            $pct = $ord > 0 ? round(($rec / $ord) * 100, 1) : 0;

            return [
                'po_number' => $po->po_number,
                'order_date' => $po->order_date?->toDateString() ?? '-',
                'supplier' => $po->supplier?->name ?? '-',
                'pr_number' => $po->requisition?->requisition_number ?? '-',
                'lines' => $po->items->count(),
                'received_pct' => $pct.'%',
                'total' => $this->minorToDecimal($po->total_minor),
                'status' => $po->status,
            ];
        })->values()->all();

        $totalVal = $this->minorToDecimal((int) $items->sum('total_minor'));

        return [
            'summary' => [
                ['label' => 'Total POs', 'value' => $items->count(), 'format' => 'number'],
                ['label' => 'Open / Partial', 'value' => $items->whereIn('status', ['APPROVED', 'PARTIALLY_RECEIVED'])->count(), 'format' => 'number'],
                ['label' => 'Fully Received', 'value' => $items->where('status', 'RECEIVED')->count(), 'format' => 'number'],
                ['label' => 'Total PO Commitment', 'value' => $totalVal, 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'po_number', 'label' => 'PO #'],
                ['key' => 'order_date', 'label' => 'Order Date'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'pr_number', 'label' => 'Linked PR'],
                ['key' => 'lines', 'label' => 'Lines', 'align' => 'right'],
                ['key' => 'received_pct', 'label' => 'Fulfillment', 'align' => 'right'],
                ['key' => 'total', 'label' => 'PO Value', 'format' => 'money', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 5. Pending PO Deliveries & Backorders
    // -------------------------------------------------------------------------
    private function pendingDeliveries(array $filters): array
    {
        $q = PurchaseOrderItem::with(['purchaseOrder.supplier:id,name', 'product:id,sku,name,unit'])
            ->whereHas('purchaseOrder', function ($pq) use ($filters) {
                $pq->whereIn('status', ['APPROVED', 'PARTIALLY_RECEIVED']);
                if (! empty($filters['supplier_id'])) {
                    $pq->where('supplier_id', (int) $filters['supplier_id']);
                }
            })
            ->whereColumn('received_qty', '<', 'ordered_qty')
            ->orderByDesc('id');

        if (! empty($filters['product_id'])) {
            $q->where('product_id', (int) $filters['product_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"))
                ->orWhereHas('purchaseOrder', fn ($poq) => $poq->where('po_number', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $pendingValMinor = 0;
        $totalPendingQty = 0;

        $rows = $items->map(function (PurchaseOrderItem $i) use (&$pendingValMinor, &$totalPendingQty) {
            $rem = max(0, round((float) $i->ordered_qty - (float) $i->received_qty, 3));
            $valMinor = Money::multiplyQuantityByUnitMinor($rem, $i->unit_price_minor)->minor;
            $pendingValMinor += $valMinor;
            $totalPendingQty += $rem;

            return [
                'po_number' => $i->purchaseOrder?->po_number ?? '-',
                'order_date' => $i->purchaseOrder?->order_date?->toDateString() ?? '-',
                'supplier' => $i->purchaseOrder?->supplier?->name ?? '-',
                'sku' => $i->product?->sku ?? '-',
                'product' => $i->product?->name ?? '-',
                'ordered_qty' => (float) $i->ordered_qty,
                'received_qty' => (float) $i->received_qty,
                'pending_qty' => $rem,
                'pending_value' => $this->minorToDecimal($valMinor),
            ];
        })->values()->all();

        return [
            'summary' => [
                ['label' => 'Backorder Lines', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Pending Units', 'value' => round($totalPendingQty, 2), 'format' => 'number'],
                ['label' => 'Pending Delivery Value', 'value' => $this->minorToDecimal($pendingValMinor), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'po_number', 'label' => 'PO #'],
                ['key' => 'order_date', 'label' => 'Order Date'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'sku', 'label' => 'SKU'],
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'ordered_qty', 'label' => 'Ordered', 'align' => 'right'],
                ['key' => 'received_qty', 'label' => 'Received', 'align' => 'right'],
                ['key' => 'pending_qty', 'label' => 'Pending Qty', 'align' => 'right'],
                ['key' => 'pending_value', 'label' => 'Pending Value', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 6. Goods Receipts (GRN) & Open GRNI Aging
    // -------------------------------------------------------------------------
    private function grnOpenGrniAging(array $filters): array
    {
        $q = ReceivingOrder::with(['purchaseOrder:id,po_number', 'supplier:id,name', 'items'])
            ->orderByDesc('received_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('received_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('received_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['supplier_id'])) {
            $q->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('grn_number', 'like', "%{$s}%")
                ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $today = Carbon::today();
        $totalGrnMinor = 0;
        $totalOpenGrniMinor = 0;
        $agedOver30Minor = 0;

        $rows = $items->map(function (ReceivingOrder $g) use ($today, &$totalGrnMinor, &$totalOpenGrniMinor, &$agedOver30Minor) {
            $openMinor = 0;
            if ($g->status === 'POSTED') {
                foreach ($g->items as $line) {
                    $remQty = max(0, round((float) $line->received_qty - (float) $line->invoiced_qty - (float) ($line->returned_qty ?? 0), 3));
                    $openMinor += Money::multiplyQuantityByUnitMinor($remQty, $line->po_unit_cost_minor)->minor;
                }
                $totalGrnMinor += $g->total_cost_minor;
                $totalOpenGrniMinor += $openMinor;
            }

            $ageDays = $g->received_date ? max(0, (int) $g->received_date->diffInDays($today, false)) : 0;
            if ($openMinor > 0 && $ageDays > 30) {
                $agedOver30Minor += $openMinor;
            }
            $bucket = $openMinor === 0 ? 'Cleared' : ($ageDays <= 30 ? '0-30 Days' : ($ageDays <= 60 ? '31-60 Days' : '60+ Days'));

            return [
                'grn_number' => $g->grn_number,
                'received_date' => $g->received_date?->toDateString() ?? '-',
                'po_number' => $g->purchaseOrder?->po_number ?? '-',
                'supplier' => $g->supplier?->name ?? '-',
                'age_days' => $ageDays,
                'aging_bucket' => $bucket,
                'total_cost' => $this->minorToDecimal($g->total_cost_minor),
                'open_grni' => $this->minorToDecimal($openMinor),
                'status' => $g->status,
            ];
        })->values()->all();

        return [
            'summary' => [
                ['label' => 'GRNs Listed', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Posted Receipt Value', 'value' => $this->minorToDecimal($totalGrnMinor), 'format' => 'money'],
                ['label' => 'Open Uninvoiced GRNI', 'value' => $this->minorToDecimal($totalOpenGrniMinor), 'format' => 'money'],
                ['label' => 'GRNI Aged >30 Days', 'value' => $this->minorToDecimal($agedOver30Minor), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'grn_number', 'label' => 'GRN #'],
                ['key' => 'received_date', 'label' => 'Received Date'],
                ['key' => 'po_number', 'label' => 'PO #'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'age_days', 'label' => 'Age (Days)', 'align' => 'right'],
                ['key' => 'aging_bucket', 'label' => 'GRNI Bucket'],
                ['key' => 'total_cost', 'label' => 'Received Value', 'format' => 'money', 'align' => 'right'],
                ['key' => 'open_grni', 'label' => 'Open GRNI', 'format' => 'money', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 7. Vendor Invoices & Unpaid AP Aging
    // -------------------------------------------------------------------------
    private function vendorApAging(array $filters): array
    {
        $q = VendorInvoice::with(['supplier:id,name', 'receivingOrder:id,grn_number'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('invoice_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('invoice_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['supplier_id'])) {
            $q->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $status = strtoupper((string) $filters['status']);
            if ($status === 'UNPAID') {
                $q->where('status', 'POSTED')->where('due_minor', '>', 0);
            } elseif ($status === 'PAID') {
                $q->where('status', 'POSTED')->where('due_minor', '=', 0);
            } else {
                $q->where('status', $status);
            }
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('document_number', 'like', "%{$s}%")
                ->orWhere('supplier_invoice_number', 'like', "%{$s}%")
                ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $today = Carbon::today();
        $totBilled = 0;
        $totPaid = 0;
        $totDue = 0;
        $totOverdue = 0;

        $rows = $items->map(function (VendorInvoice $inv) use ($today, &$totBilled, &$totPaid, &$totDue, &$totOverdue) {
            if ($inv->status === 'POSTED') {
                $totBilled += $inv->grand_total_minor;
                $totPaid += $inv->paid_minor;
                $totDue += $inv->due_minor;
            }
            $refDate = $inv->due_date ?? $inv->invoice_date;
            $overdueDays = ($inv->status === 'POSTED' && $inv->due_minor > 0 && $refDate)
                ? max(0, (int) $refDate->diffInDays($today, false))
                : 0;
            if ($overdueDays > 0 && $inv->due_minor > 0) {
                $totOverdue += $inv->due_minor;
            }

            $bucket = $inv->status !== 'POSTED'
                ? 'Reversed'
                : ($inv->due_minor === 0 ? 'Settled' : ($overdueDays === 0 ? 'Current' : ($overdueDays <= 30 ? '1-30 Overdue' : ($overdueDays <= 60 ? '31-60 Overdue' : '60+ Overdue'))));

            return [
                'document_number' => $inv->document_number,
                'supplier_invoice_number' => $inv->supplier_invoice_number,
                'invoice_date' => $inv->invoice_date?->toDateString() ?? '-',
                'due_date' => $inv->due_date?->toDateString() ?? '-',
                'supplier' => $inv->supplier?->name ?? '-',
                'aging_bucket' => $bucket,
                'grand_total' => $this->minorToDecimal($inv->grand_total_minor),
                'paid' => $this->minorToDecimal($inv->paid_minor),
                'returned' => $this->minorToDecimal((int) ($inv->returned_minor ?? 0)),
                'due' => $this->minorToDecimal($inv->due_minor),
            ];
        })->values()->all();

        return [
            'summary' => [
                ['label' => 'Vendor Invoices', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Billed', 'value' => $this->minorToDecimal($totBilled), 'format' => 'money'],
                ['label' => 'Open AP Balance', 'value' => $this->minorToDecimal($totDue), 'format' => 'money'],
                ['label' => 'Overdue AP', 'value' => $this->minorToDecimal($totOverdue), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'document_number', 'label' => 'Invoice #'],
                ['key' => 'supplier_invoice_number', 'label' => 'Vendor Ref'],
                ['key' => 'invoice_date', 'label' => 'Inv. Date'],
                ['key' => 'due_date', 'label' => 'Due Date'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'aging_bucket', 'label' => 'AP Bucket'],
                ['key' => 'grand_total', 'label' => 'Billed', 'format' => 'money', 'align' => 'right'],
                ['key' => 'paid', 'label' => 'Paid', 'format' => 'money', 'align' => 'right'],
                ['key' => 'returned', 'label' => 'Debit Notes', 'format' => 'money', 'align' => 'right'],
                ['key' => 'due', 'label' => 'Balance Due', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 8. Purchase Price Variance (PPV) Analysis
    // -------------------------------------------------------------------------
    private function purchasePriceVariance(array $filters): array
    {
        $q = VendorInvoiceItem::with(['vendorInvoice.supplier:id,name', 'product:id,sku,name'])
            ->whereHas('vendorInvoice', function ($iq) use ($filters) {
                $iq->where('status', 'POSTED');
                if (! empty($filters['date_from'])) {
                    $iq->whereDate('invoice_date', '>=', $filters['date_from']);
                }
                if (! empty($filters['date_to'])) {
                    $iq->whereDate('invoice_date', '<=', $filters['date_to']);
                }
                if (! empty($filters['supplier_id'])) {
                    $iq->where('supplier_id', (int) $filters['supplier_id']);
                }
            })
            ->orderByDesc('id');

        if (! empty($filters['product_id'])) {
            $q->where('product_id', (int) $filters['product_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"))
                ->orWhereHas('vendorInvoice', fn ($vq) => $vq->where('document_number', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $unfavMinor = (int) $items->where('variance_minor', '>', 0)->sum('variance_minor');
        $favMinor = (int) $items->where('variance_minor', '<', 0)->sum('variance_minor');
        $netPpvMinor = (int) $items->sum('variance_minor');

        $rows = $items->map(fn (VendorInvoiceItem $i) => [
            'invoice_number' => $i->vendorInvoice?->document_number ?? '-',
            'invoice_date' => $i->vendorInvoice?->invoice_date?->toDateString() ?? '-',
            'supplier' => $i->vendorInvoice?->supplier?->name ?? '-',
            'sku' => $i->product?->sku ?? '-',
            'product' => $i->product?->name ?? '-',
            'invoiced_qty' => (float) $i->invoiced_qty,
            'po_unit_cost' => $this->minorToDecimal($i->po_unit_cost_minor),
            'invoice_unit_price' => $this->minorToDecimal($i->invoice_unit_price_minor),
            'variance' => $this->minorToDecimal($i->variance_minor),
            'direction' => $i->variance_minor > 0 ? 'Unfavorable' : ($i->variance_minor < 0 ? 'Favorable' : 'Exact Match'),
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Verified Lines', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Unfavorable PPV (+)', 'value' => $this->minorToDecimal($unfavMinor), 'format' => 'money'],
                ['label' => 'Favorable PPV (-)', 'value' => $this->minorToDecimal(abs($favMinor)), 'format' => 'money'],
                ['label' => 'Net PPV Impact', 'value' => $this->minorToDecimal($netPpvMinor), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'invoice_number', 'label' => 'Invoice #'],
                ['key' => 'invoice_date', 'label' => 'Date'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'sku', 'label' => 'SKU'],
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'invoiced_qty', 'label' => 'Qty', 'align' => 'right'],
                ['key' => 'po_unit_cost', 'label' => 'PO Cost', 'format' => 'money', 'align' => 'right'],
                ['key' => 'invoice_unit_price', 'label' => 'Inv. Rate', 'format' => 'money', 'align' => 'right'],
                ['key' => 'variance', 'label' => 'Line PPV', 'format' => 'money', 'align' => 'right'],
                ['key' => 'direction', 'label' => 'Match Result'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 9. Purchase Returns & Vendor Debit Notes Ledger
    // -------------------------------------------------------------------------
    private function purchaseReturnsLedger(array $filters): array
    {
        $q = PurchaseReturn::with(['supplier:id,name', 'receivingOrder:id,grn_number', 'vendorInvoice:id,document_number', 'glTransaction:id,journal_number'])
            ->orderByDesc('return_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('return_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('return_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['supplier_id'])) {
            $q->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('return_number', 'like', "%{$s}%")->orWhere('reason', 'like', "%{$s}%"));
        }

        $items = $q->limit(500)->get();
        $posted = $items->where('status', 'POSTED');

        $rows = $items->map(fn (PurchaseReturn $r) => [
            'return_number' => $r->return_number,
            'return_date' => $r->return_date?->toDateString() ?? '-',
            'return_type' => $r->return_type === 'INVOICE_RETURN' ? 'Invoice Debit Note' : 'GRN Return',
            'source_doc' => $r->return_type === 'INVOICE_RETURN' ? ($r->vendorInvoice?->document_number ?? '-') : ($r->receivingOrder?->grn_number ?? '-'),
            'supplier' => $r->supplier?->name ?? '-',
            'reason' => $r->reason,
            'inventory_value' => $this->minorToDecimal($r->total_inventory_minor),
            'variance_value' => $this->minorToDecimal($r->total_variance_minor),
            'debit_total' => $this->minorToDecimal($r->total_return_minor),
            'gl_voucher' => $r->glTransaction?->journal_number ?? '-',
            'status' => $r->status,
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Posted Returns', 'value' => $posted->count(), 'format' => 'number'],
                ['label' => 'Inventory Reversed', 'value' => $this->minorToDecimal((int) $posted->sum('total_inventory_minor')), 'format' => 'money'],
                ['label' => 'Total Debit Notes', 'value' => $this->minorToDecimal((int) $posted->sum('total_return_minor')), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'return_number', 'label' => 'Return #'],
                ['key' => 'return_date', 'label' => 'Date'],
                ['key' => 'return_type', 'label' => 'Type'],
                ['key' => 'source_doc', 'label' => 'Source Doc'],
                ['key' => 'supplier', 'label' => 'Supplier'],
                ['key' => 'reason', 'label' => 'Reason'],
                ['key' => 'inventory_value', 'label' => 'Inventory', 'format' => 'money', 'align' => 'right'],
                ['key' => 'debit_total', 'label' => 'Debit Total', 'format' => 'money', 'align' => 'right'],
                ['key' => 'gl_voucher', 'label' => 'GL Voucher'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 10. Store Material Issuances & Consumption
    // -------------------------------------------------------------------------
    private function materialIssuancesLedger(array $filters): array
    {
        $q = MaterialIssuance::with(['department:id,name', 'employee:id,employee_code,name', 'glTransaction:id,journal_number'])
            ->orderByDesc('issuance_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('issuance_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('issuance_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['department_id'])) {
            $q->where('department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('issuance_number', 'like', "%{$s}%")->orWhere('purpose', 'like', "%{$s}%"));
        }

        $items = $q->limit(500)->get();
        $active = $items->where('status', '!=', 'REVERSED');
        $gross = (int) $active->sum('total_cost_minor');
        $ret = (int) $active->sum('returned_cost_minor');

        $rows = $items->map(fn (MaterialIssuance $m) => [
            'issuance_number' => $m->issuance_number,
            'issuance_date' => $m->issuance_date?->toDateString() ?? '-',
            'department' => $m->department?->name ?? 'General',
            'employee' => $m->employee ? "{$m->employee->name} ({$m->employee->employee_code})" : 'Store Receiver',
            'purpose' => $m->purpose,
            'gross_cost' => $this->minorToDecimal($m->total_cost_minor),
            'returned_cost' => $this->minorToDecimal($m->returned_cost_minor),
            'net_cost' => $this->minorToDecimal(max(0, $m->total_cost_minor - $m->returned_cost_minor)),
            'gl_voucher' => $m->glTransaction?->journal_number ?? '-',
            'status' => $m->status,
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Active Issuances', 'value' => $active->count(), 'format' => 'number'],
                ['label' => 'Gross Issued', 'value' => $this->minorToDecimal($gross), 'format' => 'money'],
                ['label' => 'Returned to Store', 'value' => $this->minorToDecimal($ret), 'format' => 'money'],
                ['label' => 'Net Consumption', 'value' => $this->minorToDecimal(max(0, $gross - $ret)), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'issuance_number', 'label' => 'Issuance #'],
                ['key' => 'issuance_date', 'label' => 'Date'],
                ['key' => 'department', 'label' => 'Department'],
                ['key' => 'employee', 'label' => 'Recipient'],
                ['key' => 'purpose', 'label' => 'Purpose'],
                ['key' => 'gross_cost', 'label' => 'Gross Cost', 'format' => 'money', 'align' => 'right'],
                ['key' => 'returned_cost', 'label' => 'Returned', 'format' => 'money', 'align' => 'right'],
                ['key' => 'net_cost', 'label' => 'Net Expense', 'format' => 'money', 'align' => 'right'],
                ['key' => 'gl_voucher', 'label' => 'GL Voucher'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 11. Store Material Issuance Returns
    // -------------------------------------------------------------------------
    private function materialReturnsLedger(array $filters): array
    {
        $q = MaterialIssuanceReturn::with(['issuance.department:id,name', 'issuance.employee:id,name', 'glTransaction:id,journal_number'])
            ->orderByDesc('return_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('return_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('return_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $q->whereHas('issuance', fn ($iq) => $iq->where('department_id', $deptId));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('return_number', 'like', "%{$s}%")->orWhere('reason', 'like', "%{$s}%"));
        }

        $items = $q->limit(500)->get();
        $rows = $items->map(fn (MaterialIssuanceReturn $r) => [
            'return_number' => $r->return_number,
            'return_date' => $r->return_date?->toDateString() ?? '-',
            'issuance_number' => $r->issuance?->issuance_number ?? '-',
            'department' => $r->issuance?->department?->name ?? 'General',
            'employee' => $r->issuance?->employee?->name ?? '-',
            'reason' => $r->reason,
            'restocked_value' => $this->minorToDecimal($r->total_cost_minor),
            'gl_voucher' => $r->glTransaction?->journal_number ?? '-',
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Return Slips', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Restocked Value', 'value' => $this->minorToDecimal((int) $items->sum('total_cost_minor')), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'return_number', 'label' => 'Return #'],
                ['key' => 'return_date', 'label' => 'Date'],
                ['key' => 'issuance_number', 'label' => 'Linked Issuance'],
                ['key' => 'department', 'label' => 'Department'],
                ['key' => 'employee', 'label' => 'Staff'],
                ['key' => 'reason', 'label' => 'Reason'],
                ['key' => 'restocked_value', 'label' => 'Restocked Value', 'format' => 'money', 'align' => 'right'],
                ['key' => 'gl_voucher', 'label' => 'GL Voucher'],
            ],
            'rows' => $rows,
        ];
    }

    // -------------------------------------------------------------------------
    // 12. Inventory Valuation & Low-Stock Reorder Sheet
    // -------------------------------------------------------------------------
    private function inventoryValuationReorder(array $filters): array
    {
        $q = Product::with('category:id,name')->where('is_active', true)->orderBy('name');

        if (! empty($filters['category_id'])) {
            $q->where('category_id', (int) $filters['category_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
        }

        $items = $q->get();
        $filterStatus = strtoupper((string) ($filters['status'] ?? ''));

        $totalValue = 0.0;
        $lowCount = 0;
        $outCount = 0;
        $rows = [];

        foreach ($items as $p) {
            $stock = (float) $p->current_stock;
            $min = (float) $p->minimum_stock_level;
            $cost = (float) ($p->average_cost > 0 ? $p->average_cost : $p->purchase_price);
            $val = round($stock * $cost, 2);
            $gap = max(0, round($min - $stock, 3));
            $state = $stock <= 0 ? 'OUT' : ($stock <= $min ? 'LOW' : 'OK');

            if ($filterStatus && $state !== $filterStatus) {
                continue;
            }

            $totalValue += $val;
            if ($state === 'LOW') {
                $lowCount++;
            }
            if ($state === 'OUT') {
                $outCount++;
            }

            $rows[] = [
                'sku' => $p->sku,
                'name' => $p->name,
                'category' => $p->category?->name ?? 'Uncategorized',
                'unit' => $p->unit,
                'current_stock' => $stock,
                'minimum_stock_level' => $min,
                'reorder_gap' => $gap,
                'unit_cost' => round($cost, 2),
                'valuation' => $val,
                'stock_status' => $state,
            ];
        }

        return [
            'summary' => [
                ['label' => 'Active SKUs', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Stock Valuation', 'value' => round($totalValue, 2), 'format' => 'money'],
                ['label' => 'Low Stock Items', 'value' => $lowCount, 'format' => 'number'],
                ['label' => 'Out of Stock', 'value' => $outCount, 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'sku', 'label' => 'SKU'],
                ['key' => 'name', 'label' => 'Product'],
                ['key' => 'category', 'label' => 'Category'],
                ['key' => 'unit', 'label' => 'Unit'],
                ['key' => 'current_stock', 'label' => 'On Hand', 'align' => 'right'],
                ['key' => 'minimum_stock_level', 'label' => 'Min Level', 'align' => 'right'],
                ['key' => 'reorder_gap', 'label' => 'Reorder Qty', 'align' => 'right'],
                ['key' => 'unit_cost', 'label' => 'Avg Cost', 'format' => 'money', 'align' => 'right'],
                ['key' => 'valuation', 'label' => 'Valuation', 'format' => 'money', 'align' => 'right'],
                ['key' => 'stock_status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }
}
