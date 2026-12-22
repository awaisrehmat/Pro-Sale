<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class HrTaxSlab extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'annual_from_minor' => 'integer',
            'annual_to_minor' => 'integer',
            'fixed_tax_minor' => 'integer',
            'rate_percent' => 'float',
            'is_active' => 'boolean',
        ];
    }
}
