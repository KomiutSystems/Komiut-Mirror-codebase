<?php

declare(strict_types=1);

namespace App\Enums\Boda;

/** v1 is cash only; wallet is a later phase. */
enum RidePayment: string
{
    case Cash = 'cash';
}
