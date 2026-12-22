<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class HrCandidate extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'experience_years' => 'float',
            'current_salary_minor' => 'integer',
            'expected_salary_minor' => 'integer',
            'notice_period_days' => 'integer',
            'rating' => 'integer',
            'offered_salary_minor' => 'integer',
            'offered_stipend_minor' => 'integer',
            'offered_joining_date' => 'date',
            'offer_expiry_date' => 'date',
            'offer_issued_at' => 'datetime',
            'hired_at' => 'datetime',
        ];
    }

    public function jobOpening(): BelongsTo
    {
        return $this->belongsTo(HrJobOpening::class, 'job_opening_id');
    }

    public function hiredEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'hired_employee_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function interviews(): HasMany
    {
        return $this->hasMany(HrInterview::class, 'candidate_id')->orderBy('round_number');
    }
}
