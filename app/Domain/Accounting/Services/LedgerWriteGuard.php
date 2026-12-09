<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Exceptions\DirectLedgerWriteForbiddenException;

class LedgerWriteGuard
{
    private int $depth = 0;

    public function withinEngine(callable $callback): mixed
    {
        $this->depth++;
        try {
            return $callback();
        } finally {
            $this->depth = max(0, $this->depth - 1);
        }
    }

    public function assertWritable(): void
    {
        if ($this->depth <= 0) {
            throw new DirectLedgerWriteForbiddenException(
                'Direct writes to transactions or ledger_entries are forbidden. Route all postings through AccountingPostingService.'
            );
        }
    }

    public function isWritable(): bool
    {
        return $this->depth > 0;
    }
}
