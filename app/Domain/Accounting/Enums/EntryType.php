<?php

namespace App\Domain\Accounting\Enums;

enum EntryType: string
{
    case DEBIT = 'D';
    case CREDIT = 'C';

    public function opposite(): self
    {
        return $this === self::DEBIT ? self::CREDIT : self::DEBIT;
    }
}
