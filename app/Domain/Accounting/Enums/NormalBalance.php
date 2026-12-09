<?php

namespace App\Domain\Accounting\Enums;

enum NormalBalance: string
{
    case DEBIT = 'DEBIT';
    case CREDIT = 'CREDIT';
}
