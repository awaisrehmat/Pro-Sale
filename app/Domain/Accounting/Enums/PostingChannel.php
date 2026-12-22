<?php

namespace App\Domain\Accounting\Enums;

enum PostingChannel: string
{
    case SYSTEM = 'SYSTEM';
    case MANUAL = 'MANUAL';
    case REVERSAL = 'REVERSAL';
    case MIGRATION = 'MIGRATION';
    case CLOSING = 'CLOSING';
}
