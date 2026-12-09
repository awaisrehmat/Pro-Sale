<?php

namespace App\Models;

use App\Domain\Accounting\Enums\PostingChannel;
use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany, HasOne};

class Transaction extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $appends = ['is_reversed'];

    protected function casts(): array
    {
        return [
            'posting_date' => 'date',
            'posting_channel' => PostingChannel::class,
            'total_debit_minor' => 'integer',
            'total_credit_minor' => 'integer',
            'audit_snapshot' => 'array',
            'posted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'transaction_id')->orderBy('line_no');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function reversedTransaction(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_transaction_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function getIsReversedAttribute(): bool
    {
        if ($this->relationLoaded('reversal')) {
            return $this->reversal !== null;
        }

        return $this->reversal()->exists();
    }
}
