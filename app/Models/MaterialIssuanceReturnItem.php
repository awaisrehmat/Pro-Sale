<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialIssuanceReturnItem extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'returned_qty' => 'float',
            'unit_cost_minor' => 'integer',
            'line_cost_minor' => 'integer',
        ];
    }

    public function issuanceReturn(): BelongsTo
    {
        return $this->belongsTo(MaterialIssuanceReturn::class, 'material_issuance_return_id');
    }

    public function issuanceItem(): BelongsTo
    {
        return $this->belongsTo(MaterialIssuanceItem::class, 'material_issuance_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
