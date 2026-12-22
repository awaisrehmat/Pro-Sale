<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class HrLeaveType extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'annual_quota' => 'float',
            'is_paid' => 'boolean',
            'allow_carry_forward' => 'boolean',
            'max_carry_forward' => 'float',
            'encashable' => 'boolean',
            'requires_document' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
