<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Held = 'held';
    case Disputed = 'disputed';
    case Released = 'released';
    case PaidOut = 'paid_out';
    case Refunded = 'refunded';
}
