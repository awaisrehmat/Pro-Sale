<?php

namespace App\Domain\Procurement\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Product, PurchaseOrder, Supplier};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    /**
     * Create a Purchase Order commitment memo (DRAFT). Zero GL impact.
     */
    public function create(array $data, int $userId): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            Supplier::where('is_active', true)->findOrFail($data['supplier_id']);

            $totalMinor = 0;
            $prepared = [];

            foreach ($data['items'] as $item) {
                $product = Product::where('is_active', true)->findOrFail($item['product_id']);
                $qty = (float) $item['quantity'];
                $unitMinor = isset($item['unit_price_minor'])
                    ? (int) $item['unit_price_minor']
                    : Money::fromDecimal($item['unit_price'])->minor;
                $lineMinor = Money::multiplyQuantityByUnitMinor($qty, $unitMinor)->minor;

                $totalMinor += $lineMinor;
                $prepared[] = [
                    'product_id' => $product->id,
                    'ordered_qty' => $qty,
                    'received_qty' => 0,
                    'unit_price_minor' => $unitMinor,
                    'line_total_minor' => $lineMinor,
                ];
            }

            $po = PurchaseOrder::create([
                'po_number' => Numbers::next('PORD', $data['order_date']),
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'supplier_id' => $data['supplier_id'],
                'status' => 'DRAFT',
                'total_minor' => $totalMinor,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($prepared as $line) {
                $po->items()->create($line);
            }

            return $po->load('supplier', 'items.product');
        });
    }

    /**
     * Approve a Purchase Order commitment memo. Strictly non-posting (no GL impact).
     */
    public function approve(PurchaseOrder $po, int $userId): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $userId) {
            $locked = PurchaseOrder::query()->lockForUpdate()->findOrFail($po->id);
            if ($locked->status !== 'DRAFT') {
                throw ValidationException::withMessages(['status' => 'Only DRAFT purchase orders can be approved.']);
            }

            $locked->update([
                'status' => 'APPROVED',
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            return $locked->fresh(['supplier', 'items.product']);
        });
    }
}
