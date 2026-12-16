<?php

namespace App\Domain\Accounting\Observers;

use App\Domain\Accounting\Exceptions\ImmutableLedgerException;
use App\Domain\Accounting\Services\LedgerWriteGuard;
use App\Models\Transaction;

class TransactionObserver
{
    public function creating(Transaction $transaction): void
    {
        app(LedgerWriteGuard::class)->assertWritable();
    }

    public function updating(Transaction $transaction): void
    {
        throw new ImmutableLedgerException(
            'Posted transactions are strictly immutable; call AccountingPostingService::reverseTransaction() instead.'
        );
    }

    public function deleting(Transaction $transaction): void
    {
        throw new ImmutableLedgerException(
            'Posted transactions cannot be deleted; call AccountingPostingService::reverseTransaction() instead.'
        );
    }
}
