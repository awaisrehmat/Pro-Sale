<?php

namespace App\Domain\Accounting\Enums;

enum SystemAccountTag: string
{
    case CASH_MAIN = 'CASH_MAIN';
    case BANK_MAIN = 'BANK_MAIN';
    case CARD_CLEARING = 'CARD_CLEARING';
    case OTHER_CLEARING = 'OTHER_CLEARING';
    case AR_CONTROL = 'AR_CONTROL';
    case EMPLOYEE_LOANS_RECEIVABLE = 'EMPLOYEE_LOANS_RECEIVABLE';
    case INVENTORY_ASSET = 'INVENTORY_ASSET';

    case AP_CONTROL = 'AP_CONTROL';
    case GRNI_CLEARING = 'GRNI_CLEARING';
    case TAX_PAYABLE = 'TAX_PAYABLE';
    case NET_SALARY_PAYABLE = 'NET_SALARY_PAYABLE';

    case OPENING_EQUITY = 'OPENING_EQUITY';
    case RETAINED_EARNINGS = 'RETAINED_EARNINGS';
    case MIGRATION_SUSPENSE = 'MIGRATION_SUSPENSE';

    case SALES_REVENUE = 'SALES_REVENUE';
    case SALES_DISCOUNT = 'SALES_DISCOUNT';

    case COGS_EXPENSE = 'COGS_EXPENSE';
    case PURCHASE_PRICE_VARIANCE = 'PURCHASE_PRICE_VARIANCE';
    case INVENTORY_ADJUSTMENT = 'INVENTORY_ADJUSTMENT';

    case SALARIES_EXPENSE = 'SALARIES_EXPENSE';
    case OPERATING_EXPENSE_DEFAULT = 'OPERATING_EXPENSE_DEFAULT';

    public static function forPaymentMethod(string $method): self
    {
        return match ($method) {
            'cash' => self::CASH_MAIN,
            'bank_transfer' => self::BANK_MAIN,
            'card' => self::CARD_CLEARING,
            default => self::OTHER_CLEARING,
        };
    }
}
