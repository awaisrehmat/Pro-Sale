<?php

namespace App\Domain\Accounting\Enums;

enum FiscalPeriodStatus: string
{
    case OPEN = 'OPEN';
    case SOFT_CLOSED = 'SOFT_CLOSED';
    case LOCKED = 'LOCKED';
}
