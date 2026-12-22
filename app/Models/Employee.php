<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany, HasOne};

class Employee extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected $appends = ['photo_url', 'profile_completion', 'tenure_label'];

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
            'last_salary_revised_at' => 'date',
            'base_salary_minor' => 'integer',
            'stipend_minor' => 'integer',
            'last_increment_minor' => 'integer',
            'is_active' => 'boolean',
            'is_attendance_exempt' => 'boolean',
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

    public function rosterEnrollments(): HasMany
    {
        return $this->hasMany(HrRosterEnrollment::class)->latest('effective_from');
    }

    public function activeRosterEnrollment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(HrRosterEnrollment::class)->where('is_active', true)->latest('effective_from');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(HrAttendanceRecord::class)->latest('attendance_date');
    }

    public function gracePeriods(): HasMany
    {
        return $this->hasMany(HrGracePeriod::class)->orderByDesc('year')->orderByDesc('month');
    }

    public function timeAdjustments(): HasMany
    {
        return $this->hasMany(HrTimeAdjustment::class)->latest('attendance_date');
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(HrLeaveBalance::class)->orderByDesc('year');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(HrLeaveRequest::class)->latest('from_date');
    }

    public function salaryRevisions(): HasMany
    {
        return $this->hasMany(HrSalaryRevision::class)->latest('effective_date')->latest('id');
    }

    public function warnings(): HasMany
    {
        return $this->hasMany(HrEmployeeWarning::class)->latest('issue_date')->latest('id');
    }

    public function performanceEvaluations(): HasMany
    {
        return $this->hasMany(HrPerformanceEvaluation::class)->latest('evaluation_date')->latest('id');
    }

    public function finalSettlements(): HasMany
    {
        return $this->hasMany(HrFinalSettlement::class)->latest('last_working_date')->latest('id');
    }

    public function fuelAllowance(): HasOne
    {
        return $this->hasOne(HrFuelAllowance::class);
    }

    public function fuelBills(): HasMany
    {
        return $this->hasMany(HrFuelBill::class)->latest('bill_date')->latest('id');
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? asset('storage/'.$this->photo_path) : null;
    }

    public function getProfileCompletionAttribute(): int
    {
        $checks = [
            ! empty($this->cnic),
            ! empty($this->date_of_birth),
            ! empty($this->gender),
            ! empty($this->phone) || ! empty($this->email),
            ! empty($this->emergency_contact_phone),
            ! empty($this->department_id),
            ! empty($this->designation_id) || ! empty($this->designation),
            ! empty($this->shift_id),
            ! empty($this->joining_date),
            $this->payment_mode === 'CASH' || ! empty($this->bank_account_number) || ! empty($this->iban),
        ];

        $filled = count(array_filter($checks));

        return (int) round(($filled / count($checks)) * 100);
    }

    public function getTenureLabelAttribute(): string
    {
        if (! $this->joining_date) {
            return 'N/A';
        }
        $end = $this->exit_date ?: now();
        $totalMonths = max(0, (int) $this->joining_date->diffInMonths($end));
        $years = intdiv($totalMonths, 12);
        $months = $totalMonths % 12;

        if ($years > 0 && $months > 0) {
            return "{$years}y {$months}m";
        }
        if ($years > 0) {
            return "{$years} yr".($years > 1 ? 's' : '');
        }

        return "{$months} mo".($months !== 1 ? 's' : '');
    }
}
