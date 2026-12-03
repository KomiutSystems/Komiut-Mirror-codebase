<?php

declare(strict_types=1);

namespace App\Enums\Boda;

/** Vehicle class a ride is for. Cars and tuk-tuks are later cases. */
enum RideClass: string
{
    case Boda = 'boda';
}
