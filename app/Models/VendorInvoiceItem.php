<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendorInvoiceItem extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'po_unit_cost_minor' => 'integer',
            'invoice_unit_price_minor' => 'integer',
            'grni_matched_minor' => 'integer',
            'line_total_minor' => 'integer',
            'variance_minor' => 'integer',
        ];
    }

    public function vendorInvoice(): BelongsTo
    {
        return $this->belongsTo(VendorInvoice::class);
    }

    public function receivingOrderItem(): BelongsTo
    {
        return $this->belongsTo(ReceivingOrderItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
