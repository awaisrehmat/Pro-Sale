<?php

namespace App\Domain\Sales\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    Customer,
    Employee,
    Payment,
    Product,
    Sale,
    SaleItem,
    SalesOrder,
    SalesOrderItem,
    SalesQuotation,
    SalesReturn,
};
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class SalesReportService
{
    public function catalog(): array
    {
        return [
            // Revenue
            [
                'key' => 'sales-register-margin',
                'category' => 'Revenue',
                'title' => 'Sales Register & Gross Margin',
                'subtitle' => 'Invoice-level revenue, weighted-average COGS, gross profit, and margin percentage.',
                'filters' => ['date_from', 'date_to', 'customer_id', 'status', 'search'],
            ],
            [
                'key' => 'product-profitability',
                'category' => 'Revenue',
                'title' => 'Product Profitability & COGS Analysis',
                'subtitle' => 'Units sold, net revenue, COGS, and contribution margin ranked by product.',
                'filters' => ['date_from', 'date_to', 'product_id', 'search'],
            ],
            [
                'key' => 'salesperson-performance',
                'category' => 'Revenue',
                'title' => 'Salesperson Performance Scorecard',
                'subtitle' => 'Quotations, win rates, confirmed sales orders, and invoiced revenue per rep.',
                'filters' => ['date_from', 'date_to', 'salesperson_id', 'search'],
            ],
            [
                'key' => 'sales-tax-summary',
                'category' => 'Revenue',
                'title' => 'Sales Tax / GST Collected Summary',
                'subtitle' => 'Taxable sales register and output tax collected for filing reconciliation.',
                'filters' => ['date_from', 'date_to', 'customer_id', 'search'],
            ],
            // Receivables
            [
                'key' => 'customer-ar-aging',
                'category' => 'Receivables',
                'title' => 'Customer Accounts Receivable (AR) Aging',
                'subtitle' => 'Open customer balances categorized by invoice age (Current, 1-30, 31-60, 60+ days).',
                'filters' => ['date_from', 'date_to', 'customer_id', 'status', 'search'],
            ],
            [
                'key' => 'customer-scorecard',
                'category' => 'Receivables',
                'title' => 'Customer Revenue & Collection Scorecard',
                'subtitle' => 'Customer-level billing, credit notes, collections, open AR, and collection ratio.',
                'filters' => ['date_from', 'date_to', 'customer_id', 'search'],
            ],
            [
                'key' => 'daily-collections',
                'category' => 'Receivables',
                'title' => 'Customer Receipt Collections Register',
                'subtitle' => 'Verified customer receipt vouchers across Cash, Bank Transfer, and Card channels.',
                'filters' => ['date_from', 'date_to', 'customer_id', 'search'],
            ],
            [
                'key' => 'sales-returns-ledger',
                'category' => 'Receivables',
                'title' => 'Sales Returns & Customer Credit Notes',
                'subtitle' => 'Complete audit ledger of AR credit notes, direct refunds, and restocked COGS.',
                'filters' => ['date_from', 'date_to', 'customer_id', 'status', 'search'],
            ],
            // Pipeline
            [
                'key' => 'quotation-conversion',
                'category' => 'Pipeline',
                'title' => 'Sales Quotation Conversion Funnel',
                'subtitle' => 'Quotation pipeline value, acceptance tracking, and conversion to Orders / Invoices.',
                'filters' => ['date_from', 'date_to', 'customer_id', 'status', 'search'],
            ],
            [
                'key' => 'pending-sales-orders',
                'category' => 'Pipeline',
                'title' => 'Open Sales Orders & Pending Dispatch',
                'subtitle' => 'Confirmed order lines still awaiting invoicing and customer delivery.',
                'filters' => ['customer_id', 'product_id', 'search'],
            ],
        ];
    }

    public function generate(string $reportKey, array $filters = []): array
    {
        $def = collect($this->catalog())->firstWhere('key', $reportKey);
        if (! $def) {
            throw ValidationException::withMessages(['report' => "Unknown sales report: {$reportKey}."]);
        }

        $result = match ($reportKey) {
            'sales-register-margin' => $this->salesRegisterMargin($filters),
            'product-profitability' => $this->productProfitability($filters),
            'salesperson-performance' => $this->salespersonPerformance($filters),
            'sales-tax-summary' => $this->salesTaxSummary($filters),
            'customer-ar-aging' => $this->customerArAging($filters),
            'customer-scorecard' => $this->customerScorecard($filters),
            'daily-collections' => $this->dailyCollections($filters),
            'sales-returns-ledger' => $this->salesReturnsLedger($filters),
            'quotation-conversion' => $this->quotationConversion($filters),
            'pending-sales-orders' => $this->pendingSalesOrders($filters),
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

    // 1. Sales Register & Gross Margin
    private function salesRegisterMargin(array $filters): array
    {
        $q = Sale::with(['customer:id,name', 'items'])->where('status', 'completed')->orderByDesc('sale_date')->orderByDesc('id');
        if (! empty($filters['date_from'])) {
            $q->whereDate('sale_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('sale_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('payment_status', strtolower((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('sale_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $totRev = 0.0;
        $totCogs = 0.0;
        $totDue = 0.0;

        $rows = $items->map(function (Sale $s) use (&$totRev, &$totCogs, &$totDue) {
            $rev = (float) $s->grand_total;
            $cogs = round((float) $s->items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_cost), 2);
            $profit = round($rev - $cogs, 2);
            $margin = $rev > 0 ? round(($profit / $rev) * 100, 1) : 0.0;
            $totRev += $rev;
            $totCogs += $cogs;
            $totDue += (float) $s->due_amount;

            return [
                'sale_number' => $s->sale_number,
                'sale_date' => $s->sale_date?->toDateString() ?? '-',
                'customer' => $s->customer?->name ?? '-',
                'subtotal' => (float) $s->subtotal,
                'tax' => (float) $s->tax,
                'grand_total' => $rev,
                'cogs' => $cogs,
                'gross_profit' => $profit,
                'margin_pct' => $margin.'%',
                'payment_status' => strtoupper((string) $s->payment_status),
            ];
        })->values()->all();

        $totProfit = round($totRev - $totCogs, 2);
        $avgMargin = $totRev > 0 ? round(($totProfit / $totRev) * 100, 1) : 0.0;

        return [
            'summary' => [
                ['label' => 'Sales Invoices', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Revenue', 'value' => round($totRev, 2), 'format' => 'money'],
                ['label' => 'Gross Profit', 'value' => $totProfit, 'format' => 'money'],
                ['label' => 'Avg Margin', 'value' => $avgMargin, 'format' => 'percent'],
            ],
            'columns' => [
                ['key' => 'sale_number', 'label' => 'Invoice #'],
                ['key' => 'sale_date', 'label' => 'Date'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'subtotal', 'label' => 'Subtotal', 'format' => 'money', 'align' => 'right'],
                ['key' => 'tax', 'label' => 'Tax', 'format' => 'money', 'align' => 'right'],
                ['key' => 'grand_total', 'label' => 'Total', 'format' => 'money', 'align' => 'right'],
                ['key' => 'cogs', 'label' => 'COGS', 'format' => 'money', 'align' => 'right'],
                ['key' => 'gross_profit', 'label' => 'Gross Profit', 'format' => 'money', 'align' => 'right'],
                ['key' => 'margin_pct', 'label' => 'Margin', 'align' => 'right'],
                ['key' => 'payment_status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // 2. Product Profitability & COGS Analysis
    private function productProfitability(array $filters): array
    {
        $q = SaleItem::with('product.category:id,name')
            ->whereHas('sale', function ($sq) use ($filters) {
                $sq->where('status', 'completed');
                if (! empty($filters['date_from'])) {
                    $sq->whereDate('sale_date', '>=', $filters['date_from']);
                }
                if (! empty($filters['date_to'])) {
                    $sq->whereDate('sale_date', '<=', $filters['date_to']);
                }
            });

        if (! empty($filters['product_id'])) {
            $q->where('product_id', (int) $filters['product_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
        }

        $grouped = $q->selectRaw('product_id, COALESCE(SUM(quantity), 0) as qty, COALESCE(SUM(line_total), 0) as rev, COALESCE(SUM(quantity * unit_cost), 0) as cogs')
            ->groupBy('product_id')
            ->orderByDesc('rev')
            ->get();

        $products = Product::with('category:id,name')->whereIn('id', $grouped->pluck('product_id'))->get()->keyBy('id');

        $totRev = 0.0;
        $totCogs = 0.0;
        $totQty = 0.0;
        $rows = [];

        foreach ($grouped as $g) {
            $p = $products->get($g->product_id);
            $rev = round((float) $g->rev, 2);
            $cogs = round((float) $g->cogs, 2);
            $profit = round($rev - $cogs, 2);
            $margin = $rev > 0 ? round(($profit / $rev) * 100, 1) : 0.0;
            $totRev += $rev;
            $totCogs += $cogs;
            $totQty += (float) $g->qty;

            $rows[] = [
                'sku' => $p?->sku ?? '-',
                'product' => $p?->name ?? 'Product #'.$g->product_id,
                'category' => $p?->category?->name ?? 'Uncategorized',
                'qty_sold' => round((float) $g->qty, 2),
                'revenue' => $rev,
                'cogs' => $cogs,
                'profit' => $profit,
                'margin_pct' => $margin.'%',
            ];
        }

        $totProfit = round($totRev - $totCogs, 2);

        return [
            'summary' => [
                ['label' => 'SKUs Sold', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Units Sold', 'value' => round($totQty, 2), 'format' => 'number'],
                ['label' => 'Net Product Revenue', 'value' => round($totRev, 2), 'format' => 'money'],
                ['label' => 'Contribution Profit', 'value' => $totProfit, 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'sku', 'label' => 'SKU'],
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'category', 'label' => 'Category'],
                ['key' => 'qty_sold', 'label' => 'Qty Sold', 'align' => 'right'],
                ['key' => 'revenue', 'label' => 'Net Revenue', 'format' => 'money', 'align' => 'right'],
                ['key' => 'cogs', 'label' => 'COGS', 'format' => 'money', 'align' => 'right'],
                ['key' => 'profit', 'label' => 'Gross Profit', 'format' => 'money', 'align' => 'right'],
                ['key' => 'margin_pct', 'label' => 'Margin', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // 3. Salesperson Performance Scorecard
    private function salespersonPerformance(array $filters): array
    {
        $eq = Employee::query()->orderBy('name');
        if (! empty($filters['salesperson_id'])) {
            $eq->where('id', (int) $filters['salesperson_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $eq->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('employee_code', 'like', "%{$s}%"));
        }
        $emps = $eq->get(['id', 'employee_code', 'name', 'designation']);

        $qQuery = SalesQuotation::query()->whereNotNull('salesperson_employee_id');
        $oQuery = SalesOrder::query()->whereNotNull('salesperson_employee_id')->where('status', '!=', 'CANCELLED');
        if (! empty($filters['date_from'])) {
            $qQuery->whereDate('quotation_date', '>=', $filters['date_from']);
            $oQuery->whereDate('order_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $qQuery->whereDate('quotation_date', '<=', $filters['date_to']);
            $oQuery->whereDate('order_date', '<=', $filters['date_to']);
        }

        $quotesByRep = $qQuery->get()->groupBy('salesperson_employee_id');
        $ordersByRep = $oQuery->get()->groupBy('salesperson_employee_id');

        $rows = [];
        $totOrdersVal = 0;

        foreach ($emps as $e) {
            $rq = $quotesByRep->get($e->id, collect());
            $ro = $ordersByRep->get($e->id, collect());
            if ($rq->isEmpty() && $ro->isEmpty() && empty($filters['salesperson_id'])) {
                continue;
            }
            $won = $rq->where('status', 'CONVERTED')->count();
            $winRate = $rq->count() > 0 ? round(($won / $rq->count()) * 100, 1) : 0.0;
            $ordMinor = (int) $ro->sum('grand_total_minor');
            $totOrdersVal += $ordMinor;

            $rows[] = [
                'employee_code' => $e->employee_code,
                'name' => $e->name,
                'designation' => $e->designation ?: '-',
                'quotes_count' => $rq->count(),
                'quotes_won' => $won,
                'win_rate' => $winRate.'%',
                'orders_count' => $ro->count(),
                'orders_value' => $this->minorToDecimal($ordMinor),
            ];
        }

        usort($rows, fn ($a, $b) => $b['orders_value'] <=> $a['orders_value']);

        return [
            'summary' => [
                ['label' => 'Active Reps', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Sales Orders Value', 'value' => $this->minorToDecimal($totOrdersVal), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code'],
                ['key' => 'name', 'label' => 'Sales Rep'],
                ['key' => 'designation', 'label' => 'Role'],
                ['key' => 'quotes_count', 'label' => 'Quotes', 'align' => 'right'],
                ['key' => 'quotes_won', 'label' => 'Converted', 'align' => 'right'],
                ['key' => 'win_rate', 'label' => 'Win Rate', 'align' => 'right'],
                ['key' => 'orders_count', 'label' => 'Orders', 'align' => 'right'],
                ['key' => 'orders_value', 'label' => 'Orders Value', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // 4. Sales Tax / GST Collected Summary
    private function salesTaxSummary(array $filters): array
    {
        $q = Sale::with('customer:id,name')->where('status', 'completed')->orderByDesc('sale_date')->orderByDesc('id');
        if (! empty($filters['date_from'])) {
            $q->whereDate('sale_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('sale_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('sale_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $totTaxable = round((float) $items->sum('subtotal') - (float) $items->sum('discount'), 2);
        $totTax = round((float) $items->sum('tax'), 2);
        $totGross = round((float) $items->sum('grand_total'), 2);

        $rows = $items->map(fn (Sale $s) => [
            'sale_number' => $s->sale_number,
            'sale_date' => $s->sale_date?->toDateString() ?? '-',
            'customer' => $s->customer?->name ?? '-',
            'taxable_value' => round((float) $s->subtotal - (float) $s->discount, 2),
            'tax' => (float) $s->tax,
            'grand_total' => (float) $s->grand_total,
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Taxable Invoices', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Net Taxable Value', 'value' => $totTaxable, 'format' => 'money'],
                ['label' => 'Output Tax Collected', 'value' => $totTax, 'format' => 'money'],
                ['label' => 'Gross Billed', 'value' => $totGross, 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'sale_number', 'label' => 'Invoice #'],
                ['key' => 'sale_date', 'label' => 'Date'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'taxable_value', 'label' => 'Taxable Base', 'format' => 'money', 'align' => 'right'],
                ['key' => 'tax', 'label' => 'Sales Tax / GST', 'format' => 'money', 'align' => 'right'],
                ['key' => 'grand_total', 'label' => 'Invoice Total', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // 5. Customer AR Aging
    private function customerArAging(array $filters): array
    {
        $q = Sale::with('customer:id,name')->where('status', 'completed')->orderByDesc('sale_date')->orderByDesc('id');
        if (! empty($filters['date_from'])) {
            $q->whereDate('sale_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('sale_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['status'])) {
            $st = strtoupper((string) $filters['status']);
            if ($st === 'OPEN') {
                $q->where('due_amount', '>', 0);
            } elseif ($st === 'PAID') {
                $q->where('due_amount', '<=', 0);
            }
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('sale_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $today = Carbon::today();
        $totDue = 0.0;
        $over30 = 0.0;
        $over60 = 0.0;

        $rows = $items->map(function (Sale $s) use ($today, &$totDue, &$over30, &$over60) {
            $due = (float) $s->due_amount;
            $age = $s->sale_date ? max(0, (int) $s->sale_date->diffInDays($today, false)) : 0;
            $totDue += $due;
            if ($due > 0 && $age > 30) {
                $over30 += $due;
            }
            if ($due > 0 && $age > 60) {
                $over60 += $due;
            }
            $bucket = $due <= 0 ? 'Settled' : ($age === 0 ? 'Current' : ($age <= 30 ? '1-30 Days' : ($age <= 60 ? '31-60 Days' : '60+ Days')));

            return [
                'sale_number' => $s->sale_number,
                'sale_date' => $s->sale_date?->toDateString() ?? '-',
                'customer' => $s->customer?->name ?? '-',
                'age_days' => $age,
                'aging_bucket' => $bucket,
                'grand_total' => (float) $s->grand_total,
                'paid_amount' => (float) $s->paid_amount,
                'returned_amount' => (float) ($s->returned_amount ?? 0),
                'due_amount' => $due,
            ];
        })->values()->all();

        return [
            'summary' => [
                ['label' => 'Invoices Listed', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Open AR', 'value' => round($totDue, 2), 'format' => 'money'],
                ['label' => 'Aged >30 Days', 'value' => round($over30, 2), 'format' => 'money'],
                ['label' => 'Aged >60 Days', 'value' => round($over60, 2), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'sale_number', 'label' => 'Invoice #'],
                ['key' => 'sale_date', 'label' => 'Date'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'age_days', 'label' => 'Age (Days)', 'align' => 'right'],
                ['key' => 'aging_bucket', 'label' => 'AR Bucket'],
                ['key' => 'grand_total', 'label' => 'Billed', 'format' => 'money', 'align' => 'right'],
                ['key' => 'paid_amount', 'label' => 'Paid', 'format' => 'money', 'align' => 'right'],
                ['key' => 'returned_amount', 'label' => 'Credits', 'format' => 'money', 'align' => 'right'],
                ['key' => 'due_amount', 'label' => 'Balance Due', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // 6. Customer Revenue & Collection Scorecard
    private function customerScorecard(array $filters): array
    {
        $cq = Customer::query()->orderBy('name');
        if (! empty($filters['customer_id'])) {
            $cq->where('id', (int) $filters['customer_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $cq->where(fn ($sub) => $sub->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"));
        }
        $customers = $cq->get();

        $sq = Sale::where('status', 'completed');
        if (! empty($filters['date_from'])) {
            $sq->whereDate('sale_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $sq->whereDate('sale_date', '<=', $filters['date_to']);
        }
        $byCust = $sq->selectRaw('customer_id, COUNT(*) as cnt, COALESCE(SUM(grand_total), 0) as billed, COALESCE(SUM(paid_amount), 0) as paid, COALESCE(SUM(COALESCE(returned_amount, 0)), 0) as returned, COALESCE(SUM(due_amount), 0) as due')
            ->groupBy('customer_id')->get()->keyBy('customer_id');

        $rows = [];
        $totBilled = 0.0;
        $totPaid = 0.0;
        $totDue = 0.0;

        foreach ($customers as $c) {
            $stat = $byCust->get($c->id);
            if (! $stat && empty($filters['customer_id'])) {
                continue;
            }
            $billed = round((float) ($stat->billed ?? 0), 2);
            $paid = round((float) ($stat->paid ?? 0), 2);
            $ret = round((float) ($stat->returned ?? 0), 2);
            $due = round((float) ($stat->due ?? 0), 2);
            $netBillable = max(0, $billed - $ret);
            $collPct = $netBillable > 0 ? round(min(100, ($paid / $netBillable) * 100), 1) : 100.0;

            $totBilled += $billed;
            $totPaid += $paid;
            $totDue += $due;

            $rows[] = [
                'customer_name' => $c->name,
                'phone' => $c->phone ?: '-',
                'invoices' => (int) ($stat->cnt ?? 0),
                'billed' => $billed,
                'returned' => $ret,
                'collected' => $paid,
                'open_ar' => $due,
                'collection_pct' => $collPct.'%',
            ];
        }

        usort($rows, fn ($a, $b) => $b['billed'] <=> $a['billed']);

        return [
            'summary' => [
                ['label' => 'Active Customers', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Billed', 'value' => round($totBilled, 2), 'format' => 'money'],
                ['label' => 'Total Collected', 'value' => round($totPaid, 2), 'format' => 'money'],
                ['label' => 'Open Receivables', 'value' => round($totDue, 2), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'customer_name', 'label' => 'Customer'],
                ['key' => 'phone', 'label' => 'Phone'],
                ['key' => 'invoices', 'label' => 'Invoices', 'align' => 'right'],
                ['key' => 'billed', 'label' => 'Total Billed', 'format' => 'money', 'align' => 'right'],
                ['key' => 'returned', 'label' => 'Credit Notes', 'format' => 'money', 'align' => 'right'],
                ['key' => 'collected', 'label' => 'Collected', 'format' => 'money', 'align' => 'right'],
                ['key' => 'open_ar', 'label' => 'Open AR', 'format' => 'money', 'align' => 'right'],
                ['key' => 'collection_pct', 'label' => 'Collection %', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // 7. Customer Receipt Collections Register
    private function dailyCollections(array $filters): array
    {
        $q = Payment::with(['customer:id,name', 'sale:id,sale_number'])
            ->where('payment_type', 'customer_payment')
            ->where('is_reversed', false)
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('payment_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('payment_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('payment_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $rows = $items->map(fn (Payment $p) => [
            'payment_number' => $p->payment_number,
            'payment_date' => $p->payment_date?->toDateString() ?? '-',
            'customer' => $p->customer?->name ?? '-',
            'sale_number' => $p->sale?->sale_number ?? 'On-Account',
            'payment_method' => strtoupper(str_replace('_', ' ', (string) $p->payment_method)),
            'reference_number' => $p->reference_number ?: '-',
            'amount' => (float) $p->amount,
        ])->values()->all();

        $cashTotal = round((float) $items->where('payment_method', 'cash')->sum('amount'), 2);
        $bankTotal = round((float) $items->where('payment_method', 'bank_transfer')->sum('amount'), 2);

        return [
            'summary' => [
                ['label' => 'Receipt Vouchers', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Total Collected', 'value' => round((float) $items->sum('amount'), 2), 'format' => 'money'],
                ['label' => 'Cash Receipts', 'value' => $cashTotal, 'format' => 'money'],
                ['label' => 'Bank Receipts', 'value' => $bankTotal, 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'payment_number', 'label' => 'Receipt #'],
                ['key' => 'payment_date', 'label' => 'Date'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'sale_number', 'label' => 'Linked Invoice'],
                ['key' => 'payment_method', 'label' => 'Channel'],
                ['key' => 'reference_number', 'label' => 'Reference'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    // 8. Sales Returns & Customer Credit Notes
    private function salesReturnsLedger(array $filters): array
    {
        $q = SalesReturn::with(['sale:id,sale_number', 'customer:id,name', 'glTransaction:id,journal_number'])
            ->orderByDesc('return_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('return_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('return_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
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

        $rows = $items->map(fn (SalesReturn $r) => [
            'return_number' => $r->return_number,
            'return_date' => $r->return_date?->toDateString() ?? '-',
            'sale_number' => $r->sale?->sale_number ?? '-',
            'customer' => $r->customer?->name ?? '-',
            'refund_mode' => str_replace('_', ' ', (string) $r->refund_mode),
            'reason' => $r->reason,
            'credit_total' => $this->minorToDecimal($r->total_credit_minor),
            'cogs_restocked' => $this->minorToDecimal($r->total_cogs_minor),
            'gl_voucher' => $r->glTransaction?->journal_number ?? '-',
            'status' => $r->status,
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Posted Credit Notes', 'value' => $posted->count(), 'format' => 'number'],
                ['label' => 'Total Credits Issued', 'value' => $this->minorToDecimal((int) $posted->sum('total_credit_minor')), 'format' => 'money'],
                ['label' => 'Inventory Restocked', 'value' => $this->minorToDecimal((int) $posted->sum('total_cogs_minor')), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'return_number', 'label' => 'Credit Note #'],
                ['key' => 'return_date', 'label' => 'Date'],
                ['key' => 'sale_number', 'label' => 'Invoice #'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'refund_mode', 'label' => 'Mode'],
                ['key' => 'reason', 'label' => 'Reason'],
                ['key' => 'credit_total', 'label' => 'Credit Total', 'format' => 'money', 'align' => 'right'],
                ['key' => 'cogs_restocked', 'label' => 'COGS Restocked', 'format' => 'money', 'align' => 'right'],
                ['key' => 'gl_voucher', 'label' => 'GL Voucher'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // 9. Sales Quotation Conversion Funnel
    private function quotationConversion(array $filters): array
    {
        $q = SalesQuotation::with(['customer:id,name', 'salesperson:id,name', 'convertedSalesOrder:id,order_number', 'convertedSale:id,sale_number'])
            ->orderByDesc('quotation_date')
            ->orderByDesc('id');

        if (! empty($filters['date_from'])) {
            $q->whereDate('quotation_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $q->whereDate('quotation_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['customer_id'])) {
            $q->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->where('quotation_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $converted = $items->where('status', 'CONVERTED');
        $convRate = $items->count() > 0 ? round(($converted->count() / $items->count()) * 100, 1) : 0.0;

        $rows = $items->map(fn (SalesQuotation $sq) => [
            'quotation_number' => $sq->quotation_number,
            'quotation_date' => $sq->quotation_date?->toDateString() ?? '-',
            'valid_until' => $sq->valid_until?->toDateString() ?? '-',
            'customer' => $sq->customer?->name ?? '-',
            'salesperson' => $sq->salesperson?->name ?? '-',
            'grand_total' => $this->minorToDecimal($sq->grand_total_minor),
            'converted_doc' => $sq->convertedSalesOrder?->order_number ?? $sq->convertedSale?->sale_number ?? '-',
            'status' => $sq->status,
        ])->values()->all();

        return [
            'summary' => [
                ['label' => 'Total Quotations', 'value' => $items->count(), 'format' => 'number'],
                ['label' => 'Converted Quotes', 'value' => $converted->count(), 'format' => 'number'],
                ['label' => 'Conversion Rate', 'value' => $convRate, 'format' => 'percent'],
                ['label' => 'Quoted Value', 'value' => $this->minorToDecimal((int) $items->sum('grand_total_minor')), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'quotation_number', 'label' => 'Quote #'],
                ['key' => 'quotation_date', 'label' => 'Date'],
                ['key' => 'valid_until', 'label' => 'Valid Until'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'salesperson', 'label' => 'Sales Rep'],
                ['key' => 'grand_total', 'label' => 'Quoted Value', 'format' => 'money', 'align' => 'right'],
                ['key' => 'converted_doc', 'label' => 'Converted To'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $rows,
        ];
    }

    // 10. Open Sales Orders & Pending Dispatch
    private function pendingSalesOrders(array $filters): array
    {
        $q = SalesOrderItem::with(['order.customer:id,name', 'product:id,sku,name,unit'])
            ->whereHas('order', function ($oq) use ($filters) {
                $oq->whereIn('status', ['CONFIRMED', 'PARTIALLY_INVOICED']);
                if (! empty($filters['customer_id'])) {
                    $oq->where('customer_id', (int) $filters['customer_id']);
                }
            })
            ->whereColumn('invoiced_qty', '<', 'ordered_qty')
            ->orderByDesc('id');

        if (! empty($filters['product_id'])) {
            $q->where('product_id', (int) $filters['product_id']);
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $q->where(fn ($sub) => $sub->whereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"))
                ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', "%{$s}%")));
        }

        $items = $q->limit(500)->get();
        $totPendingQty = 0.0;
        $totPendingMinor = 0;

        $rows = $items->map(function (SalesOrderItem $i) use (&$totPendingQty, &$totPendingMinor) {
            $rem = max(0, round((float) $i->ordered_qty - (float) $i->invoiced_qty, 3));
            $valMinor = Money::multiplyQuantityByUnitMinor($rem, $i->unit_price_minor)->minor;
            $totPendingQty += $rem;
            $totPendingMinor += $valMinor;

            return [
                'order_number' => $i->order?->order_number ?? '-',
                'order_date' => $i->order?->order_date?->toDateString() ?? '-',
                'eta' => $i->order?->expected_delivery_date?->toDateString() ?? '-',
                'customer' => $i->order?->customer?->name ?? '-',
                'sku' => $i->product?->sku ?? '-',
                'product' => $i->product?->name ?? '-',
                'ordered_qty' => (float) $i->ordered_qty,
                'invoiced_qty' => (float) $i->invoiced_qty,
                'pending_qty' => $rem,
                'pending_value' => $this->minorToDecimal($valMinor),
            ];
        })->values()->all();

        return [
            'summary' => [
                ['label' => 'Pending Order Lines', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Units Awaiting Dispatch', 'value' => round($totPendingQty, 2), 'format' => 'number'],
                ['label' => 'Pending Dispatch Value', 'value' => $this->minorToDecimal($totPendingMinor), 'format' => 'money'],
            ],
            'columns' => [
                ['key' => 'order_number', 'label' => 'Order #'],
                ['key' => 'order_date', 'label' => 'Order Date'],
                ['key' => 'eta', 'label' => 'ETA'],
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'sku', 'label' => 'SKU'],
                ['key' => 'product', 'label' => 'Product'],
                ['key' => 'ordered_qty', 'label' => 'Ordered', 'align' => 'right'],
                ['key' => 'invoiced_qty', 'label' => 'Invoiced', 'align' => 'right'],
                ['key' => 'pending_qty', 'label' => 'Pending', 'align' => 'right'],
                ['key' => 'pending_value', 'label' => 'Pending Value', 'format' => 'money', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }
}
