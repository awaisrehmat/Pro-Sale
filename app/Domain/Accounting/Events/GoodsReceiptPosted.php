<?php

namespace App\Domain\Accounting\Events;

use App\Models\ReceivingOrder;

final readonly class GoodsReceiptPosted
{
    public function __construct(
        public ReceivingOrder $receivingOrder,
        public int $actorId,
    ) {}
}
