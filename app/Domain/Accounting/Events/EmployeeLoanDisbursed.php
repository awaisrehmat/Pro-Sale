<?php

namespace App\Domain\Accounting\Events;

use App\Models\EmployeeLoan;

final readonly class EmployeeLoanDisbursed
{
    public function __construct(
        public EmployeeLoan $loan,
        public int $actorId,
    ) {}
}
