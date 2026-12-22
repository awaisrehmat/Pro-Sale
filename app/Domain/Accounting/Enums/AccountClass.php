<?php

namespace App\Domain\Accounting\Enums;

enum AccountClass: string
{
    case ASSET = 'ASSET';
    case LIABILITY = 'LIABILITY';
    case EQUITY = 'EQUITY';
    case REVENUE = 'REVENUE';
    case COGS = 'COGS';
    case EXPENSE = 'EXPENSE';

    public function defaultNormalBalance(): NormalBalance
    {
        return match ($this) {
            self::ASSET, self::COGS, self::EXPENSE => NormalBalance::DEBIT,
            self::LIABILITY, self::EQUITY, self::REVENUE => NormalBalance::CREDIT,
        };
    }
}
