<?php

declare(strict_types=1);

namespace App\Enums\Boda;

enum RiderStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Suspended = 'suspended';
    case Rejected = 'rejected';
}
