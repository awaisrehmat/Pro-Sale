<?php

namespace App\Models;

use App\Domain\Accounting\Enums\{EntryType, SubledgerType};
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerEntry extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $table = 'ledger_entries';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'posting_date' => 'date',
            'entry_type' => EntryType::class,
            'debit_minor' => 'integer',
            'credit_minor' => 'integer',
            'subledger_type' => SubledgerType::class,
            'subledger_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'account_id');
    }

    public function fiscalPeriod(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class);
    }
}
