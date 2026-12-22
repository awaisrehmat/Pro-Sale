<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrFuelRate extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'petrol_rate_minor' => 'integer',
            'diesel_rate_minor' => 'integer',
            'hobc_rate_minor' => 'integer',
            'effective_date' => 'date',
            'is_current' => 'boolean',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function rateMinorFor(string $fuelType): int
    {
        return match (strtoupper($fuelType)) {
            'DIESEL' => (int) $this->diesel_rate_minor,
            'HOBC' => (int) $this->hobc_rate_minor,
            default => (int) $this->petrol_rate_minor,
        };
    }

    public static function currentForActiveCompany(): self
    {
        $current = self::where('is_current', true)->orderByDesc('effective_date')->orderByDesc('id')->first();
        if ($current) {
            return $current;
        }

        return self::create([
            'petrol_rate_minor' => 262_00,
            'diesel_rate_minor' => 270_00,
            'hobc_rate_minor' => 305_00,
            'effective_date' => now()->toDateString(),
            'remarks' => 'Initial default market fuel rates',
            'is_current' => true,
        ]);
    }
}
