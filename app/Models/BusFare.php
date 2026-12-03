<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A price the crew set for their own bus on one leg of a route. Read through
 * App\Services\Fares\BusFares; tenancy comes from the vehicle, which every
 * caller has already resolved, so there is no global scope here.
 */
class BusFare extends Model
{
    protected $fillable = ['vehicle_id', 'route_id', 'from_place_id', 'to_place_id', 'amount', 'set_by'];

    protected $casts = ['amount' => 'float'];
}
