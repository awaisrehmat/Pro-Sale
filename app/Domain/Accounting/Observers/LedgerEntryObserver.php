<?php

namespace App\Domain\Accounting\Observers;

use App\Domain\Accounting\Exceptions\ImmutableLedgerException;
use App\Domain\Accounting\Services\LedgerWriteGuard;
use App\Models\LedgerEntry;

class LedgerEntryObserver
{
    public function creating(LedgerEntry $entry): void
    {
        app(LedgerWriteGuard::class)->assertWritable();
    }

    public function updating(LedgerEntry $entry): void
    {
        throw new ImmutableLedgerException(
            'Posted ledger_entries are strictly immutable; call AccountingPostingService::reverseTransaction() instead.'
        );
    }

    public function deleting(LedgerEntry $entry): void
    {
        throw new ImmutableLedgerException(
            'Posted ledger_entries cannot be deleted; call AccountingPostingService::reverseTransaction() instead.'
        );
    }
}
