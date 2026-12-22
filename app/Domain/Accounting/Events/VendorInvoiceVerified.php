<?php

namespace App\Domain\Accounting\Events;

use App\Models\VendorInvoice;

final readonly class VendorInvoiceVerified
{
    public function __construct(
        public VendorInvoice $vendorInvoice,
        public int $actorId,
    ) {}
}
