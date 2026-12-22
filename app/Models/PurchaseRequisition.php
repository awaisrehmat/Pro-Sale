<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class PurchaseRequisition extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'requisition_date' => 'date',
            'required_by_date' => 'date',
            'estimated_total_minor' => 'integer',
            'hod_approved_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(HrDepartment::class, 'department_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by_employee_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseRequisitionItem::class)->orderBy('id');
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(VendorQuotation::class)->orderBy('total_minor');
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_requisition_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function hodApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hod_approved_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
