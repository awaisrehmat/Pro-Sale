<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaterialIssuanceItem extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'issued_qty' => 'float',
            'returned_qty' => 'float',
            'unit_cost_minor' => 'integer',
            'line_cost_minor' => 'integer',
        ];
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(MaterialIssuance::class, 'material_issuance_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
