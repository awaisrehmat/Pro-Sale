<?php

namespace App\Domain\Accounting\Enums;

enum SubledgerType: string
{
    case VENDOR = 'VENDOR';
    case CUSTOMER = 'CUSTOMER';
    case EMPLOYEE = 'EMPLOYEE';
    case BANK = 'BANK';
}
