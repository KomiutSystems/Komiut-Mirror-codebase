<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One set or reset of a bus fare. Append-only: new_amount null is a reset,
 * old_amount null is a first price.
 */
class BusFareChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['vehicle_id', 'sacco_id', 'route_id', 'from_place_id', 'to_place_id', 'old_amount', 'new_amount', 'user_id'];

    protected $casts = ['old_amount' => 'float', 'new_amount' => 'float', 'created_at' => 'datetime'];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class)->withoutGlobalScopes();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
