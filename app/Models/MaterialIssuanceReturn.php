<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class MaterialIssuanceReturn extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'reversed_at' => 'datetime',
            'total_cost_minor' => 'integer',
        ];
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(MaterialIssuance::class, 'material_issuance_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(MaterialIssuanceReturnItem::class);
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }

    public function reversalTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'reversal_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
