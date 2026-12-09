<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class Employee extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected $appends = ['photo_url'];

    protected function casts(): array
    {
        return [
            'cnic_expiry_date' => 'date',
            'date_of_birth' => 'date',
            'joining_date' => 'date',
            'probation_end_date' => 'date',
            'confirmation_date' => 'date',
            'contract_end_date' => 'date',
            'exit_date' => 'date',
            'status_changed_at' => 'date',
            'base_salary_minor' => 'integer',
            'stipend_minor' => 'integer',
            'is_active' => 'boolean',
            'tax_exempt' => 'boolean',
            'eobi_enabled' => 'boolean',
            'pf_enabled' => 'boolean',
            'pf_employee_percent' => 'float',
            'pf_employer_percent' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(HrDepartment::class, 'department_id');
    }

    public function designationRef(): BelongsTo
    {
        return $this->belongsTo(HrDesignation::class, 'designation_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(HrLocation::class, 'location_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(HrShift::class, 'shift_id');
    }

    public function reportingManager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reporting_manager_id');
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(self::class, 'reporting_manager_id');
    }

    public function qualifications(): HasMany
    {
        return $this->hasMany(HrEmployeeQualification::class)->orderByDesc('passing_year');
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(HrEmployeeExperience::class)->orderByDesc('from_date');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(HrEmployeeDocument::class)->latest();
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(HrEmployeeStatusLog::class)->latest('effective_date')->latest('id');
    }

    public function loans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class)->latest('disbursed_date');
    }

    public function payrollItems(): HasMany
    {
        return $this->hasMany(PayrollItem::class)->latest();
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? asset('storage/'.$this->photo_path) : null;
    }
}
