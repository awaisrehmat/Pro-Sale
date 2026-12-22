<?php

namespace App\Domain\Accounting\Events;

use App\Models\PayrollRun;

final readonly class PayrollPosted
{
    public function __construct(
        public PayrollRun $payrollRun,
        public int $actorId,
    ) {}
}
