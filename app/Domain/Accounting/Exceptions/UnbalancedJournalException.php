<?php

namespace App\Domain\Accounting\Exceptions;

use RuntimeException;

class UnbalancedJournalException extends RuntimeException
{
    public function __construct(
        public readonly int $debitMinor,
        public readonly int $creditMinor,
        string $message = '',
    ) {
        $delta = $debitMinor - $creditMinor;
        parent::__construct(
            $message ?: sprintf(
                'Journal entry is unbalanced: debits (%d minor) != credits (%d minor), delta = %d minor.',
                $debitMinor,
                $creditMinor,
                $delta
            )
        );
    }
}
