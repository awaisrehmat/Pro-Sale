<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class HrRoster extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'weekly_schedule' => 'array',
            'grace_in_minutes' => 'integer',
            'grace_out_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function defaultShift(): BelongsTo
    {
        return $this->belongsTo(HrShift::class, 'default_shift_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(HrRosterEnrollment::class, 'roster_id');
    }

    public function activeEnrollments(): HasMany
    {
        return $this->hasMany(HrRosterEnrollment::class, 'roster_id')->where('is_active', true);
    }
}
