<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    Product,
    PurchaseOrder,
    PurchaseRequisition,
    ReceivingOrder,
    ReceivingOrderItem,
    Supplier,
    VendorInvoice,
    VendorQuotation,
};
use App\Services\FinancialYearService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProcurementWorkflowService
{
    public const REQ_TYPES = ['GOODS', 'ASSETS', 'SERVICES'];

    public const PRIORITIES = ['NORMAL', 'URGENT', 'CRITICAL'];

    public function __construct(
        private readonly PurchaseOrderService $poService,
    ) {}

    /**
     * Executive Procurement Dashboard snapshot: 6 KPIs, 3-Way Pipeline metrics, Top Suppliers, Low-Stock Reorder Watchlist.
     */
    public function dashboard(): array
    {
        $openReqs = PurchaseRequisition::whereIn('status', ['DRAFT', 'SUBMITTED', 'HOD_APPROVED', 'APPROVED'])->count();
        $pendingApprovalReqs = PurchaseRequisition::whereIn('status', ['SUBMITTED', 'HOD_APPROVED'])->count();
        $activeQuotes = VendorQuotation::whereIn('status', ['RECEIVED', 'SHORTLISTED'])->count();
        $openPos = PurchaseOrder::whereIn('status', ['DRAFT', 'APPROVED', 'PARTIALLY_RECEIVED'])->get();
        $openPosCount = $openPos->count();
        $openPosValueMinor = (int) $openPos->sum('total_minor');

        // Open GRNI Clearing liability (received_qty > invoiced_qty + returned_qty on POSTED receiving orders)
        $openGrnItems = ReceivingOrderItem::query()
            ->whereHas('receivingOrder', fn ($q) => $q->where('status', 'POSTED'))
            ->whereRaw('(received_qty - invoiced_qty - COALESCE(returned_qty, 0)) > 0')
            ->get();

        $openGrniMinor = 0;
        foreach ($openGrnItems as $item) {
            $remQty = max(0, round((float) $item->received_qty - (float) $item->invoiced_qty - (float) ($item->returned_qty ?? 0), 3));
            $openGrniMinor += Money::multiplyQuantityByUnitMinor($remQty, $item->po_unit_cost_minor)->minor;
        }
        $uninvoicedGrnCount = ReceivingOrder::where('status', 'POSTED')
            ->whereHas('items', fn ($q) => $q->whereRaw('(received_qty - invoiced_qty - COALESCE(returned_qty, 0)) > 0'))
            ->count();

        $unpaidInvoices = VendorInvoice::where('status', 'POSTED')->where('due_minor', '>', 0)->get();
        $unpaidApMinor = (int) $unpaidInvoices->sum('due_minor');
        $unpaidApCount = $unpaidInvoices->count();

        // Low-Stock Reorder Watchlist
        $lowStockProducts = Product::where('is_active', true)
            ->whereColumn('current_stock', '<=', 'minimum_stock_level')
            ->orderByRaw('(current_stock - minimum_stock_level) asc')
            ->limit(12)
            ->get(['id', 'sku', 'name', 'unit', 'current_stock', 'minimum_stock_level', 'purchase_price']);

        // Top Suppliers by Posted PO + Vendor Invoice Spend
        $topSuppliers = PurchaseOrder::with('supplier:id,name,phone')
            ->where('status', '!=', 'CANCELLED')
            ->selectRaw('supplier_id, COUNT(*) as po_count, COALESCE(SUM(total_minor), 0) as total_spend_minor')
            ->groupBy('supplier_id')
            ->orderByDesc('total_spend_minor')
            ->limit(6)
            ->get()
            ->map(fn ($r) => [
                'supplier_id' => $r->supplier_id,
                'supplier_name' => $r->supplier?->name ?? 'Supplier #'.$r->supplier_id,
                'po_count' => (int) $r->po_count,
                'total_spend_minor' => (int) $r->total_spend_minor,
            ])
            ->values();

        // Recent Requisitions & Pending Quotations
        $recentRequisitions = PurchaseRequisition::with(['department:id,code,name', 'requester:id,employee_code,name'])
            ->withCount(['items', 'quotations'])
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        $recentPos = PurchaseOrder::with('supplier:id,name')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        return [
            'kpis' => [
                'open_requisitions' => $openReqs,
                'pending_approval_requisitions' => $pendingApprovalReqs,
                'active_quotations' => $activeQuotes,
                'open_pos_count' => $openPosCount,
                'open_pos_value_minor' => $openPosValueMinor,
                'uninvoiced_grns_count' => $uninvoicedGrnCount,
                'open_grni_minor' => $openGrniMinor,
                'unpaid_ap_count' => $unpaidApCount,
                'unpaid_ap_minor' => $unpaidApMinor,
                'low_stock_count' => $lowStockProducts->count(),
            ],
            'pipeline' => [
                ['stage' => 'Requisitions', 'count' => PurchaseRequisition::count(), 'open' => $openReqs],
                ['stage' => 'Vendor Quotes', 'count' => VendorQuotation::count(), 'open' => $activeQuotes],
                ['stage' => 'Purchase Orders', 'count' => PurchaseOrder::count(), 'open' => $openPosCount],
                ['stage' => 'Goods Receipts (GRN)', 'count' => ReceivingOrder::where('status', 'POSTED')->count(), 'open' => $uninvoicedGrnCount],
                ['stage' => 'Vendor Invoices', 'count' => VendorInvoice::where('status', 'POSTED')->count(), 'open' => $unpaidApCount],
            ],
            'top_suppliers' => $topSuppliers,
            'low_stock_watchlist' => $lowStockProducts,
            'recent_requisitions' => $recentRequisitions,
            'recent_pos' => $recentPos,
        ];
    }

    // =========================================================================
    // Purchase & Demand Requisitions
    // =========================================================================
    public function saveRequisition(array $data, ?int $userId = null, ?PurchaseRequisition $existing = null): PurchaseRequisition
    {
        return DB::transaction(function () use ($data, $userId, $existing): PurchaseRequisition {
            app(FinancialYearService::class)->lockActive();

            if ($existing && ! in_array($existing->status, ['DRAFT', 'SUBMITTED'], true)) {
                throw ValidationException::withMessages(['status' => 'Only DRAFT or SUBMITTED requisitions can be edited.']);
            }

            $itemsInput = array_values((array) ($data['items'] ?? []));
            if (empty($itemsInput)) {
                throw ValidationException::withMessages(['items' => 'Add at least one requested item.']);
            }

            $reqType = strtoupper((string) ($data['requisition_type'] ?? 'GOODS'));
            if (! in_array($reqType, self::REQ_TYPES, true)) {
                $reqType = 'GOODS';
            }

            $priority = strtoupper((string) ($data['priority'] ?? 'NORMAL'));
            if (! in_array($priority, self::PRIORITIES, true)) {
                $priority = 'NORMAL';
            }

            $reqDate = Carbon::parse($data['requisition_date'] ?? now()->toDateString());
            $status = ! empty($data['submit_now']) ? 'SUBMITTED' : ($existing?->status ?? 'DRAFT');

            $totalMinor = 0;
            $preparedItems = [];

            foreach ($itemsInput as $idx => $row) {
                $product = ! empty($row['product_id']) ? Product::find($row['product_id']) : null;
                $desc = trim((string) ($row['item_description'] ?? $product?->name ?? ''));
                if ($desc === '') {
                    throw ValidationException::withMessages(["items.{$idx}" => 'Each line requires a product or item description.']);
                }

                $qty = round((float) ($row['requested_qty'] ?? 0), 3);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(["items.{$idx}" => 'Requested quantity must be greater than zero.']);
                }

                $estUnitMinor = isset($row['estimated_unit_price']) && $row['estimated_unit_price'] !== ''
                    ? Money::fromDecimal($row['estimated_unit_price'])->minor
                    : ($product ? Money::fromDecimal($product->purchase_price ?? 0)->minor : 0);

                $lineTotalMinor = Money::multiplyQuantityByUnitMinor($qty, $estUnitMinor)->minor;
                $totalMinor += $lineTotalMinor;

                $preparedItems[] = [
                    'product_id' => $product?->id,
                    'item_description' => $desc,
                    'unit_label' => trim((string) ($row['unit_label'] ?? $product?->unit ?? 'pc')),
                    'requested_qty' => $qty,
                    'estimated_unit_price_minor' => $estUnitMinor,
                    'estimated_line_total_minor' => $lineTotalMinor,
                    'specs' => ! empty($row['specs']) ? trim((string) $row['specs']) : null,
                ];
            }

            $attrs = [
                'requisition_type' => $reqType,
                'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : null,
                'requested_by_employee_id' => ! empty($data['requested_by_employee_id']) ? (int) $data['requested_by_employee_id'] : null,
                'requisition_date' => $reqDate->toDateString(),
                'required_by_date' => ! empty($data['required_by_date']) ? Carbon::parse($data['required_by_date'])->toDateString() : null,
                'priority' => $priority,
                'status' => $status,
                'estimated_total_minor' => $totalMinor,
                'justification' => ! empty($data['justification']) ? trim((string) $data['justification']) : null,
            ];

            if ($existing) {
                $existing->update($attrs);
                $existing->items()->delete();
                foreach ($preparedItems as $line) {
                    $existing->items()->create($line);
                }

                return $existing->fresh($this->requisitionRelations());
            }

            $attrs['requisition_number'] = $this->nextNumber(PurchaseRequisition::class, 'requisition_number', 'PR', (int) $reqDate->year);
            $attrs['created_by'] = $userId;

            $pr = PurchaseRequisition::create($attrs);
            foreach ($preparedItems as $line) {
                $pr->items()->create($line);
            }

            return $pr->fresh($this->requisitionRelations());
        });
    }

    public function transitionRequisition(PurchaseRequisition $pr, string $action, ?string $reason, int $userId): PurchaseRequisition
    {
        return DB::transaction(function () use ($pr, $action, $reason, $userId): PurchaseRequisition {
            $locked = PurchaseRequisition::query()->lockForUpdate()->findOrFail($pr->id);
            $action = strtolower($action);

            if ($action === 'submit') {
                if ($locked->status !== 'DRAFT') {
                    throw ValidationException::withMessages(['status' => 'Only DRAFT requisitions can be submitted.']);
                }
                $locked->update(['status' => 'SUBMITTED']);
            } elseif ($action === 'hod_approve') {
                if (! in_array($locked->status, ['DRAFT', 'SUBMITTED'], true)) {
                    throw ValidationException::withMessages(['status' => 'Requisition is not awaiting HOD approval.']);
                }
                $locked->update([
                    'status' => 'HOD_APPROVED',
                    'hod_approved_by' => $userId,
                    'hod_approved_at' => now(),
                ]);
            } elseif ($action === 'approve') {
                if (! in_array($locked->status, ['DRAFT', 'SUBMITTED', 'HOD_APPROVED'], true)) {
                    throw ValidationException::withMessages(['status' => 'Only open requisitions can receive final Procurement approval.']);
                }
                $locked->update([
                    'status' => 'APPROVED',
                    'hod_approved_by' => $locked->hod_approved_by ?? $userId,
                    'hod_approved_at' => $locked->hod_approved_at ?? now(),
                    'approved_by' => $userId,
                    'approved_at' => now(),
                ]);
            } elseif ($action === 'reject') {
                if (! in_array($locked->status, ['DRAFT', 'SUBMITTED', 'HOD_APPROVED', 'APPROVED'], true)) {
                    throw ValidationException::withMessages(['status' => 'Converted or merged requisitions cannot be rejected.']);
                }
                $locked->update([
                    'status' => 'REJECTED',
                    'rejection_reason' => trim((string) ($reason ?: 'Rejected by reviewer')),
                ]);
            } else {
                throw ValidationException::withMessages(['action' => 'Invalid requisition action.']);
            }

            return $locked->fresh($this->requisitionRelations());
        });
    }

    /**
     * Merge 2 or more APPROVED requisitions into one consolidated APPROVED requisition (sag-erp feature).
     */
    public function mergeRequisitions(array $requisitionIds, int $userId, ?string $justification = null): PurchaseRequisition
    {
        return DB::transaction(function () use ($requisitionIds, $userId, $justification): PurchaseRequisition {
            app(FinancialYearService::class)->lockActive();
            $sources = PurchaseRequisition::with('items')
                ->whereIn('id', $requisitionIds)
                ->lockForUpdate()
                ->get();

            if ($sources->count() < 2) {
                throw ValidationException::withMessages(['requisition_ids' => 'Select at least 2 approved requisitions to merge.']);
            }

            foreach ($sources as $src) {
                if ($src->status !== 'APPROVED') {
                    throw ValidationException::withMessages([
                        'requisition_ids' => "Requisition {$src->requisition_number} must be APPROVED before merging.",
                    ]);
                }
            }

            // Consolidate items with matching product_id, keeping custom lines distinct
            $grouped = [];
            foreach ($sources as $src) {
                foreach ($src->items as $item) {
                    $key = $item->product_id ? 'prod_'.$item->product_id : 'custom_'.$item->id;
                    if (! isset($grouped[$key])) {
                        $grouped[$key] = [
                            'product_id' => $item->product_id,
                            'item_description' => $item->item_description,
                            'unit_label' => $item->unit_label,
                            'requested_qty' => 0.0,
                            'estimated_unit_price_minor' => $item->estimated_unit_price_minor,
                            'specs' => $item->specs,
                        ];
                    }
                    $grouped[$key]['requested_qty'] = round($grouped[$key]['requested_qty'] + (float) $item->requested_qty, 3);
                }
            }

            $totalMinor = 0;
            foreach ($grouped as &$g) {
                $g['estimated_line_total_minor'] = Money::multiplyQuantityByUnitMinor($g['requested_qty'], $g['estimated_unit_price_minor'])->minor;
                $totalMinor += $g['estimated_line_total_minor'];
            }
            unset($g);

            $today = now();
            $mergedNumbers = $sources->pluck('requisition_number')->implode(', ');
            $first = $sources->first();

            $consolidated = PurchaseRequisition::create([
                'requisition_number' => $this->nextNumber(PurchaseRequisition::class, 'requisition_number', 'PR', (int) $today->year),
                'requisition_type' => $first->requisition_type,
                'department_id' => $first->department_id,
                'requested_by_employee_id' => $first->requested_by_employee_id,
                'requisition_date' => $today->toDateString(),
                'required_by_date' => $sources->min('required_by_date'),
                'priority' => $sources->contains('priority', 'CRITICAL') ? 'CRITICAL' : ($sources->contains('priority', 'URGENT') ? 'URGENT' : 'NORMAL'),
                'status' => 'APPROVED',
                'estimated_total_minor' => $totalMinor,
                'justification' => $justification ?: "Consolidated merge of requisitions: {$mergedNumbers}",
                'created_by' => $userId,
                'hod_approved_by' => $userId,
                'hod_approved_at' => now(),
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            foreach ($grouped as $line) {
                $consolidated->items()->create($line);
            }

            foreach ($sources as $src) {
                $src->update([
                    'status' => 'MERGED',
                    'merged_into_requisition_id' => $consolidated->id,
                ]);
            }

            return $consolidated->fresh($this->requisitionRelations());
        });
    }

    // =========================================================================
    // Competing Vendor Quotations & Comparative Statement (L1 Analysis)
    // =========================================================================
    public function storeQuotation(array $data, int $userId): VendorQuotation
    {
        return DB::transaction(function () use ($data, $userId): VendorQuotation {
            app(FinancialYearService::class)->lockActive();
            $pr = PurchaseRequisition::with('items')->findOrFail($data['purchase_requisition_id']);

            if (! in_array($pr->status, ['APPROVED', 'CONVERTED'], true)) {
                throw ValidationException::withMessages(['purchase_requisition_id' => 'Quotations can only be recorded against an APPROVED Purchase Requisition.']);
            }
            if ($pr->status === 'CONVERTED') {
                throw ValidationException::withMessages(['purchase_requisition_id' => 'This requisition has already been awarded and converted to a Purchase Order.']);
            }

            Supplier::where('is_active', true)->findOrFail($data['supplier_id']);

            $itemsInput = array_values((array) ($data['items'] ?? []));
            if (empty($itemsInput)) {
                throw ValidationException::withMessages(['items' => 'Provide quoted unit prices for at least one item.']);
            }

            $prItemsById = $pr->items->keyBy('id');
            $subtotalMinor = 0;
            $preparedItems = [];

            foreach ($itemsInput as $idx => $row) {
                $prItem = ! empty($row['purchase_requisition_item_id'])
                    ? $prItemsById->get((int) $row['purchase_requisition_item_id'])
                    : null;

                $productId = ! empty($row['product_id']) ? (int) $row['product_id'] : $prItem?->product_id;
                $desc = trim((string) ($row['item_description'] ?? $prItem?->item_description ?? ''));
                $qty = round((float) ($row['quantity'] ?? $prItem?->requested_qty ?? 0), 3);
                $unitMinor = Money::fromDecimal($row['unit_price'] ?? 0)->minor;

                if ($desc === '' || $qty <= 0) {
                    throw ValidationException::withMessages(["items.{$idx}" => 'Each quoted item requires description and positive quantity.']);
                }

                $lineTotalMinor = Money::multiplyQuantityByUnitMinor($qty, $unitMinor)->minor;
                $subtotalMinor += $lineTotalMinor;

                $preparedItems[] = [
                    'purchase_requisition_item_id' => $prItem?->id,
                    'product_id' => $productId,
                    'item_description' => $desc,
                    'quantity' => $qty,
                    'unit_price_minor' => $unitMinor,
                    'line_total_minor' => $lineTotalMinor,
                    'remarks' => ! empty($row['remarks']) ? trim((string) $row['remarks']) : null,
                ];
            }

            $taxMinor = ! empty($data['tax']) ? Money::fromDecimal($data['tax'])->minor : 0;
            $discountMinor = ! empty($data['discount']) ? Money::fromDecimal($data['discount'])->minor : 0;
            $totalMinor = max(0, $subtotalMinor + $taxMinor - $discountMinor);

            $qDate = Carbon::parse($data['quotation_date'] ?? now()->toDateString());

            $quotation = VendorQuotation::create([
                'purchase_requisition_id' => $pr->id,
                'supplier_id' => (int) $data['supplier_id'],
                'quotation_number' => $this->nextNumber(VendorQuotation::class, 'quotation_number', 'QTN', (int) $qDate->year),
                'supplier_quote_ref' => ! empty($data['supplier_quote_ref']) ? trim((string) $data['supplier_quote_ref']) : null,
                'quotation_date' => $qDate->toDateString(),
                'valid_until' => ! empty($data['valid_until']) ? Carbon::parse($data['valid_until'])->toDateString() : null,
                'delivery_days' => max(0, (int) ($data['delivery_days'] ?? 7)),
                'payment_terms' => ! empty($data['payment_terms']) ? trim((string) $data['payment_terms']) : 'Net 30 Days',
                'subtotal_minor' => $subtotalMinor,
                'tax_minor' => $taxMinor,
                'discount_minor' => $discountMinor,
                'total_minor' => $totalMinor,
                'status' => 'RECEIVED',
                'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $userId,
            ]);

            foreach ($preparedItems as $line) {
                $quotation->items()->create($line);
            }

            $this->recomputeLowestBidFlags($pr->id);

            return $quotation->fresh($this->quotationRelations());
        });
    }

    /**
     * Build a side-by-side Comparative Statement matrix for a Purchase Requisition with L1 highlighting.
     */
    public function comparativeStatement(PurchaseRequisition $pr): array
    {
        $pr->load(['department:id,code,name', 'requester:id,employee_code,name', 'items.product:id,sku,name']);
        $quotations = VendorQuotation::with(['supplier:id,name,phone,email', 'items', 'awardedPurchaseOrder:id,po_number,status'])
            ->where('purchase_requisition_id', $pr->id)
            ->orderBy('total_minor')
            ->get();

        $lowestTotal = $quotations->where('status', '!=', 'REJECTED')->min('total_minor');

        $matrixRows = [];
        foreach ($pr->items as $prItem) {
            $quotesMap = [];
            $lowestUnit = null;

            foreach ($quotations as $q) {
                $match = $q->items->first(fn ($qi) => (int) $qi->purchase_requisition_item_id === (int) $prItem->id
                    || ($prItem->product_id && (int) $qi->product_id === (int) $prItem->product_id));

                if ($match) {
                    if ($q->status !== 'REJECTED' && ($lowestUnit === null || $match->unit_price_minor < $lowestUnit)) {
                        $lowestUnit = $match->unit_price_minor;
                    }
                    $quotesMap[$q->id] = [
                        'unit_price_minor' => $match->unit_price_minor,
                        'line_total_minor' => $match->line_total_minor,
                        'remarks' => $match->remarks,
                    ];
                } else {
                    $quotesMap[$q->id] = null;
                }
            }

            foreach ($quotesMap as $qId => $entry) {
                if ($entry !== null) {
                    $quotesMap[$qId]['is_lowest_line'] = $lowestUnit !== null && $entry['unit_price_minor'] === $lowestUnit;
                }
            }

            $matrixRows[] = [
                'requisition_item_id' => $prItem->id,
                'product_id' => $prItem->product_id,
                'sku' => $prItem->product?->sku,
                'item_description' => $prItem->item_description,
                'unit_label' => $prItem->unit_label,
                'requested_qty' => (float) $prItem->requested_qty,
                'estimated_unit_price_minor' => $prItem->estimated_unit_price_minor,
                'quotes' => $quotesMap,
            ];
        }

        return [
            'requisition' => $pr,
            'quotations' => $quotations,
            'lowest_total_minor' => $lowestTotal,
            'matrix_rows' => $matrixRows,
        ];
    }

    /**
     * Award a winning Vendor Quotation & atomically convert it into a Purchase Order in our 3-Way Match Engine!
     */
    public function awardQuotation(VendorQuotation $quotation, array $options, int $userId): VendorQuotation
    {
        return DB::transaction(function () use ($quotation, $options, $userId): VendorQuotation {
            app(FinancialYearService::class)->lockActive();
            /** @var VendorQuotation $locked */
            $locked = VendorQuotation::query()->with(['items', 'requisition', 'supplier'])->lockForUpdate()->findOrFail($quotation->id);

            if ($locked->status === 'AWARDED') {
                throw ValidationException::withMessages(['status' => 'This quotation has already been awarded.']);
            }
            if ($locked->status === 'REJECTED') {
                throw ValidationException::withMessages(['status' => 'Rejected quotations cannot be awarded.']);
            }

            $pr = PurchaseRequisition::query()->lockForUpdate()->findOrFail($locked->purchase_requisition_id);
            if ($pr->status === 'CONVERTED') {
                throw ValidationException::withMessages(['purchase_requisition_id' => 'Another quotation has already been awarded for this requisition.']);
            }

            $poId = null;
            $catalogItems = $locked->items->filter(fn ($i) => ! empty($i->product_id))->values();
            $createPo = array_key_exists('create_po', $options) ? (bool) $options['create_po'] : $catalogItems->isNotEmpty();

            if ($createPo) {
                if ($catalogItems->isEmpty()) {
                    throw ValidationException::withMessages([
                        'create_po' => 'No catalog products are linked on this quotation to generate an inventory Purchase Order. Uncheck "Auto-Create PO" to record a service award only.',
                    ]);
                }

                $orderDate = Carbon::parse($options['order_date'] ?? now()->toDateString())->toDateString();
                $expectedDate = ! empty($options['expected_date'])
                    ? Carbon::parse($options['expected_date'])->toDateString()
                    : Carbon::parse($orderDate)->addDays(max(1, (int) $locked->delivery_days))->toDateString();

                $po = $this->poService->create([
                    'order_date' => $orderDate,
                    'expected_date' => $expectedDate,
                    'supplier_id' => $locked->supplier_id,
                    'notes' => trim("Awarded from {$locked->quotation_number} / {$pr->requisition_number}. ".($options['notes'] ?? '')),
                    'items' => $catalogItems->map(fn ($i) => [
                        'product_id' => $i->product_id,
                        'quantity' => $i->quantity,
                        'unit_price_minor' => $i->unit_price_minor,
                    ])->all(),
                ], $userId);

                $po->update([
                    'purchase_requisition_id' => $pr->id,
                    'vendor_quotation_id' => $locked->id,
                ]);

                if (! empty($options['auto_approve_po'])) {
                    $this->poService->approve($po, $userId);
                }

                $poId = $po->id;
            }

            // Mark competing quotes on this requisition as REJECTED and award winner
            VendorQuotation::where('purchase_requisition_id', $pr->id)
                ->where('id', '!=', $locked->id)
                ->whereIn('status', ['RECEIVED', 'SHORTLISTED'])
                ->update(['status' => 'REJECTED']);

            $locked->update([
                'status' => 'AWARDED',
                'awarded_purchase_order_id' => $poId,
                'awarded_by' => $userId,
                'awarded_at' => now(),
            ]);

            $pr->update(['status' => 'CONVERTED']);

            return $locked->fresh($this->quotationRelations());
        });
    }

    public function requisitionRelations(): array
    {
        return [
            'department:id,code,name',
            'requester:id,employee_code,name,department_id',
            'items.product:id,sku,name,unit,purchase_price',
            'quotations.supplier:id,name',
            'mergedInto:id,requisition_number',
            'creator:id,name',
            'hodApprover:id,name',
            'approver:id,name',
        ];
    }

    public function quotationRelations(): array
    {
        return [
            'requisition:id,requisition_number,requisition_type,status,department_id',
            'requisition.department:id,code,name',
            'supplier:id,name,phone,email',
            'items.product:id,sku,name,unit',
            'awardedPurchaseOrder:id,po_number,status,total_minor',
            'creator:id,name',
            'awarder:id,name',
        ];
    }

    protected function recomputeLowestBidFlags(int $requisitionId): void
    {
        $quotes = VendorQuotation::where('purchase_requisition_id', $requisitionId)
            ->where('status', '!=', 'REJECTED')
            ->get();

        $minTotal = $quotes->min('total_minor');
        foreach ($quotes as $q) {
            $isLowest = $minTotal !== null && $q->total_minor === $minTotal;
            if ((bool) $q->is_lowest_bid !== $isLowest) {
                $q->update(['is_lowest_bid' => $isLowest]);
            }
        }
    }

    protected function nextNumber(string $modelClass, string $column, string $prefix, int $year): string
    {
        $companyId = app(\App\Tenancy\CompanyContext::class)->requireId();
        $head = "{$prefix}-{$year}-";
        $latest = $modelClass::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where($column, 'like', "{$head}%")
            ->orderByDesc('id')
            ->value($column);
        $existingMax = ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) ? (int) $m[1] : 0;

        return \App\Support\Numbers::nextSequential($prefix, (string) $year, $head, 4, $existingMax, $companyId);
    }
}
