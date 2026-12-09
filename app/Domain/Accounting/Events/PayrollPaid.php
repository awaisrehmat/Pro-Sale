<?php

namespace App\Domain\Accounting\Events;

use App\Models\PayrollRun;

final readonly class PayrollPaid
{
    public function __construct(
        public PayrollRun $payrollRun,
        public string $paymentMethod,
        public string $paymentDate,
        public int $actorId,
    ) {}
}
