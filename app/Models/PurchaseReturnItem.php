<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnItem extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'returned_qty' => 'float',
            'inventory_unit_cost_minor' => 'integer',
            'vendor_unit_price_minor' => 'integer',
            'inventory_line_minor' => 'integer',
            'variance_line_minor' => 'integer',
            'vendor_line_minor' => 'integer',
        ];
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function receivingOrderItem(): BelongsTo
    {
        return $this->belongsTo(ReceivingOrderItem::class);
    }

    public function vendorInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(VendorInvoiceItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
