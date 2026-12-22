<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class FixedAsset extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date',
            'in_service_date' => 'date',
            'last_depreciated_at' => 'date',
            'disposal_date' => 'date',
            'acquisition_cost_minor' => 'integer',
            'salvage_value_minor' => 'integer',
            'useful_life_months' => 'integer',
            'annual_rate_percent' => 'float',
            'accumulated_depreciation_minor' => 'integer',
            'net_book_value_minor' => 'integer',
            'disposal_proceeds_minor' => 'integer',
            'disposal_gain_loss_minor' => 'integer',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(HrDepartment::class, 'department_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(HrLocation::class, 'location_id');
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'custodian_employee_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function acquisitionGlTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'acquisition_gl_transaction_id');
    }

    public function disposalGlTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'disposal_gl_transaction_id');
    }

    public function depreciationLines(): HasMany
    {
        return $this->hasMany(FixedAssetDepreciationLine::class, 'fixed_asset_id')->orderByDesc('period_year')->orderByDesc('period_month');
    }
}
