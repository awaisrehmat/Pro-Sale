<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    MaterialIssuance,
    MaterialIssuanceItem,
    MaterialIssuanceReturn,
    Product,
    PurchaseRequisition,
};
use App\Services\{FinancialYearService, StockService};
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaterialIssuanceService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly AccountingPostingService $accounting,
        private readonly ChartOfAccountsService $coa,
    ) {}

    /**
     * List store material issuances + summary KPIs.
     */
    public function list(array $filters = []): array
    {
        $query = MaterialIssuance::with([
            'department:id,code,name',
            'employee:id,employee_code,name,department_id',
            'requisition:id,requisition_number',
            'glTransaction:id,journal_number,posting_date',
            'reversalTransaction:id,journal_number,posting_date',
            'creator:id,name',
            'items.product:id,sku,name,unit,current_stock',
            'returns:id,material_issuance_id,return_number,return_date,status,total_cost_minor',
        ])->orderByDesc('id');

        if (! empty($filters['department_id'])) {
            $query->where('department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', strtoupper((string) $filters['status']));
        }
        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->where('issuance_number', 'like', "%{$s}%")
                    ->orWhere('purpose', 'like', "%{$s}%")
                    ->orWhere('reference_no', 'like', "%{$s}%")
                    ->orWhereHas('department', fn ($dq) => $dq->where('name', 'like', "%{$s}%"))
                    ->orWhereHas('employee', fn ($eq) => $eq->where('name', 'like', "%{$s}%"));
            });
        }

        $issuances = $query->limit(200)->get();

        $active = MaterialIssuance::where('status', '!=', 'REVERSED');
        $totalIssuedMinor = (int) (clone $active)->sum('total_cost_minor');
        $totalReturnedMinor = (int) (clone $active)->sum('returned_cost_minor');

        return [
            'kpis' => [
                'total_issuances' => (clone $active)->count(),
                'total_issued_minor' => $totalIssuedMinor,
                'total_returned_minor' => $totalReturnedMinor,
                'net_consumption_minor' => max(0, $totalIssuedMinor - $totalReturnedMinor),
            ],
            'issuances' => $issuances,
        ];
    }

    /**
     * List all store material issuance returns.
     */
    public function listReturns(array $filters = []): array
    {
        $query = MaterialIssuanceReturn::with([
            'issuance:id,issuance_number,department_id,employee_id,purpose',
            'issuance.department:id,code,name',
            'issuance.employee:id,employee_code,name',
            'glTransaction:id,journal_number,posting_date',
            'creator:id,name',
            'items.product:id,sku,name,unit',
        ])->orderByDesc('id');

        if (! empty($filters['search'])) {
            $s = trim((string) $filters['search']);
            $query->where(function ($q) use ($s) {
                $q->where('return_number', 'like', "%{$s}%")
                    ->orWhere('reason', 'like', "%{$s}%")
                    ->orWhereHas('issuance', fn ($iq) => $iq->where('issuance_number', 'like', "%{$s}%"));
            });
        }

        return $query->limit(200)->get()->toArray();
    }

    /**
     * Issue material from store to a department / employee (DR OPERATING_EXPENSE_DEFAULT / CR INVENTORY_ASSET).
     */
    public function issue(array $data, int $userId): MaterialIssuance
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->coa->ensureSeededForActiveCompany();

            if (! empty($data['purchase_requisition_id'])) {
                PurchaseRequisition::findOrFail($data['purchase_requisition_id']);
            }

            $requested = collect($data['items'])->sortBy('product_id')->values();
            $products = Product::query()
                ->whereIn('id', $requested->pluck('product_id')->unique()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $prepared = [];
            $totalCostMinor = 0;

            foreach ($requested as $index => $row) {
                /** @var Product|null $product */
                $product = $products->get($row['product_id']);
                if (! $product) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => 'Selected product was not found.']);
                }

                $qty = round((float) $row['issued_qty'], 3);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(["items.{$index}.issued_qty" => 'Issued quantity must be greater than zero.']);
                }
                if ($qty > (float) $product->current_stock) {
                    throw ValidationException::withMessages([
                        "items.{$index}.issued_qty" => "Only {$product->current_stock} {$product->unit} of {$product->name} available in store.",
                    ]);
                }

                $unitCostDecimal = (float) ($product->average_cost > 0 ? $product->average_cost : $product->purchase_price);
                $unitCostMinor = Money::fromDecimal($unitCostDecimal)->minor;
                $lineCostMinor = Money::multiplyQuantityByUnitMinor($qty, $unitCostMinor)->minor;
                $totalCostMinor += $lineCostMinor;

                $prepared[] = [
                    'product' => $product,
                    'issued_qty' => $qty,
                    'unit_cost_decimal' => $unitCostDecimal,
                    'unit_cost_minor' => $unitCostMinor,
                    'line_cost_minor' => $lineCostMinor,
                    'notes' => $row['notes'] ?? null,
                ];
            }

            $issuance = MaterialIssuance::create([
                'issuance_number' => Numbers::next('MIS', $data['issuance_date']),
                'issuance_date' => $data['issuance_date'],
                'purchase_requisition_id' => $data['purchase_requisition_id'] ?? null,
                'department_id' => $data['department_id'] ?? null,
                'employee_id' => $data['employee_id'] ?? null,
                'purpose' => trim((string) $data['purpose']),
                'reference_no' => ! empty($data['reference_no']) ? trim((string) $data['reference_no']) : null,
                'status' => 'POSTED',
                'total_cost_minor' => $totalCostMinor,
                'returned_cost_minor' => 0,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $entry) {
                /** @var Product $product */
                $product = $entry['product'];
                $issuance->items()->create([
                    'product_id' => $product->id,
                    'issued_qty' => $entry['issued_qty'],
                    'returned_qty' => 0,
                    'unit_cost_minor' => $entry['unit_cost_minor'],
                    'line_cost_minor' => $entry['line_cost_minor'],
                    'notes' => $entry['notes'],
                ]);

                $this->stock->move(
                    $product,
                    0,
                    $entry['issued_qty'],
                    'material_issuance',
                    $issuance,
                    $issuance->issuance_number,
                    $entry['unit_cost_decimal'],
                    $userId,
                    $issuance->purpose,
                    $data['issuance_date'],
                );
            }

            if ($totalCostMinor > 0) {
                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'STORE_MATERIAL_ISSUANCE',
                    postingDate: $data['issuance_date'],
                    idempotencyKey: "material_issuance:{$issuance->id}:v1",
                    createdBy: $userId,
                )
                    ->source('material_issuance', $issuance->id)
                    ->description("Store material issuance {$issuance->issuance_number}: {$issuance->purpose}")
                    ->auditSnapshot([
                        'issuance_number' => $issuance->issuance_number,
                        'department_id' => $issuance->department_id,
                        'employee_id' => $issuance->employee_id,
                        'total_cost_minor' => $totalCostMinor,
                    ])
                    ->debit(
                        SystemAccountTag::OPERATING_EXPENSE_DEFAULT,
                        $totalCostMinor,
                        null,
                        null,
                        "Store consumption for {$issuance->issuance_number}"
                    )
                    ->credit(
                        SystemAccountTag::INVENTORY_ASSET,
                        $totalCostMinor,
                        null,
                        null,
                        "Inventory issued on {$issuance->issuance_number}"
                    );

                $tx = $this->accounting->post($builder);
                $issuance->update(['gl_transaction_id' => $tx->id]);
            }

            return $issuance->fresh(['department', 'employee', 'requisition', 'items.product', 'glTransaction.entries.account']);
        });
    }

    /**
     * Record unused material returned back to store (DR INVENTORY_ASSET / CR OPERATING_EXPENSE_DEFAULT).
     */
    public function recordReturn(MaterialIssuance $issuance, array $data, int $userId): MaterialIssuanceReturn
    {
        return DB::transaction(function () use ($issuance, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->coa->ensureSeededForActiveCompany();

            $locked = MaterialIssuance::query()->lockForUpdate()->findOrFail($issuance->id);
            if (! in_array($locked->status, ['POSTED', 'PARTIALLY_RETURNED'], true)) {
                throw ValidationException::withMessages(['status' => 'Only POSTED or PARTIALLY_RETURNED issuances accept returns.']);
            }

            $requested = collect($data['items'])->sortBy('material_issuance_item_id')->values();
            $issuanceItems = MaterialIssuanceItem::query()
                ->where('material_issuance_id', $locked->id)
                ->whereIn('id', $requested->pluck('material_issuance_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $products = Product::query()
                ->whereIn('id', $issuanceItems->pluck('product_id')->unique()->sort()->values())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $prepared = [];
            $totalCostMinor = 0;

            foreach ($requested as $index => $row) {
                /** @var MaterialIssuanceItem|null $line */
                $line = $issuanceItems->get($row['material_issuance_item_id']);
                if (! $line) {
                    throw ValidationException::withMessages([
                        "items.{$index}.material_issuance_item_id" => 'Selected item does not belong to this issuance.',
                    ]);
                }

                $qty = round((float) $row['returned_qty'], 3);
                $remaining = round((float) $line->issued_qty - (float) $line->returned_qty, 3);
                if ($qty <= 0 || $qty > $remaining) {
                    throw ValidationException::withMessages([
                        "items.{$index}.returned_qty" => "Return quantity ({$qty}) exceeds unreturned issued quantity ({$remaining}).",
                    ]);
                }

                $lineCostMinor = Money::multiplyQuantityByUnitMinor($qty, $line->unit_cost_minor)->minor;
                $totalCostMinor += $lineCostMinor;

                $prepared[] = [
                    'issuance_item' => $line,
                    'product' => $products->get($line->product_id),
                    'returned_qty' => $qty,
                    'unit_cost_minor' => $line->unit_cost_minor,
                    'line_cost_minor' => $lineCostMinor,
                ];
            }

            $return = MaterialIssuanceReturn::create([
                'return_number' => Numbers::next('MIR', $data['return_date']),
                'material_issuance_id' => $locked->id,
                'return_date' => $data['return_date'],
                'status' => 'POSTED',
                'reason' => trim((string) $data['reason']),
                'total_cost_minor' => $totalCostMinor,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $entry) {
                /** @var MaterialIssuanceItem $line */
                $line = $entry['issuance_item'];
                /** @var Product $product */
                $product = $entry['product'];
                $qty = $entry['returned_qty'];
                $unitCostDecimal = Money::fromMinor($entry['unit_cost_minor'])->toFloat();

                $return->items()->create([
                    'material_issuance_item_id' => $line->id,
                    'product_id' => $product->id,
                    'returned_qty' => $qty,
                    'unit_cost_minor' => $entry['unit_cost_minor'],
                    'line_cost_minor' => $entry['line_cost_minor'],
                ]);

                $line->update([
                    'returned_qty' => round((float) $line->returned_qty + $qty, 3),
                ]);

                // Restore stock + weighted average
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
                    'material_issuance_return',
                    $return,
                    $return->return_number,
                    $unitCostDecimal,
                    $userId,
                    $return->reason,
                    $data['return_date'],
                );
            }

            $allReturned = $locked->items()->get()->every(
                fn (MaterialIssuanceItem $i) => round((float) $i->returned_qty, 3) >= round((float) $i->issued_qty, 3)
            );
            $locked->update([
                'returned_cost_minor' => $locked->returned_cost_minor + $totalCostMinor,
                'status' => $allReturned ? 'RETURNED' : 'PARTIALLY_RETURNED',
            ]);

            if ($totalCostMinor > 0) {
                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'STORE_MATERIAL_ISSUANCE_RETURN',
                    postingDate: $data['return_date'],
                    idempotencyKey: "material_issuance_return:{$return->id}:v1",
                    createdBy: $userId,
                )
                    ->source('material_issuance_return', $return->id)
                    ->description("Material return {$return->return_number} from {$locked->issuance_number}: {$return->reason}")
                    ->auditSnapshot([
                        'return_number' => $return->return_number,
                        'material_issuance_id' => $locked->id,
                        'total_cost_minor' => $totalCostMinor,
                    ])
                    ->debit(
                        SystemAccountTag::INVENTORY_ASSET,
                        $totalCostMinor,
                        null,
                        null,
                        "Inventory returned to store on {$return->return_number}"
                    )
                    ->credit(
                        SystemAccountTag::OPERATING_EXPENSE_DEFAULT,
                        $totalCostMinor,
                        null,
                        null,
                        "Expense credit for returned store material {$return->return_number}"
                    );

                $tx = $this->accounting->post($builder);
                $return->update(['gl_transaction_id' => $tx->id]);
            }

            return $return->fresh(['issuance.department', 'issuance.employee', 'items.product', 'glTransaction.entries.account']);
        });
    }

    /**
     * Reverse a posted Material Issuance (only if no active issuance returns exist).
     */
    public function reverseIssuance(MaterialIssuance $issuance, string $reason, int $userId): MaterialIssuance
    {
        return DB::transaction(function () use ($issuance, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = MaterialIssuance::query()->with(['items', 'returns'])->lockForUpdate()->findOrFail($issuance->id);

            if ($locked->status === 'REVERSED') {
                throw ValidationException::withMessages(['status' => 'Material issuance is already reversed.']);
            }
            if ($locked->returns->contains(fn ($r) => $r->status === 'POSTED')) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot reverse an issuance that already has returned items. All material returns are logged separately.',
                ]);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            foreach ($locked->items->sortBy('product_id') as $item) {
                $product = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                $qty = (float) $item->issued_qty;
                $unitCost = Money::fromMinor($item->unit_cost_minor)->toFloat();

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
                    'material_issuance_reversal',
                    $locked,
                    $locked->issuance_number,
                    $unitCost,
                    $userId,
                    $reason,
                    $reversalDate,
                );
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

            return $locked->fresh(['department', 'employee', 'items.product', 'glTransaction', 'reversalTransaction']);
        });
    }
}
