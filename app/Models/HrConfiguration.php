<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class HrConfiguration extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'gratuity_start_days' => 'integer',
            'max_loan_salary_multiplier' => 'float',
            'max_loan_installments' => 'integer',
            'minutes_per_deduction' => 'integer',
            'late_days_per_deduction' => 'integer',
            'default_annual_leaves' => 'integer',
            'default_sick_leaves' => 'integer',
            'default_casual_leaves' => 'integer',
        ];
    }

    public static function forActiveCompany(): self
    {
        return self::firstOrCreate([], [
            'gratuity_start_days' => 365,
            'max_loan_salary_multiplier' => 3.00,
            'max_loan_installments' => 12,
            'minutes_per_deduction' => 180,
            'late_days_per_deduction' => 3,
            'default_annual_leaves' => 14,
            'default_sick_leaves' => 8,
            'default_casual_leaves' => 10,
            'default_deduction_method' => 'ALL',
        ]);
    }
}
