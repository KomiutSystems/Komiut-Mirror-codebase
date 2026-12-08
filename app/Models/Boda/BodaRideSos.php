<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** An SOS raised on a ride. One open row per (ride, side, raiser); a repeat updates it. */
class BodaRideSos extends Model
{
    use StampsBrand;

    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $table = 'boda_ride_sos';

    protected $fillable = [
        'brand', 'ride_id', 'side', 'user_id', 'rider_id', 'share_id',
        'latitude', 'longitude', 'accuracy_m', 'status', 'raised_count', 'last_raised_at',
        'platform_notification_id', 'resolved_at', 'resolved_by', 'resolution_note',
    ];

    protected $casts = [
        'ride_id' => 'integer',
        'user_id' => 'integer',
        'rider_id' => 'integer',
        'share_id' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'accuracy_m' => 'float',
        'raised_count' => 'integer',
        'platform_notification_id' => 'integer',
        'resolved_by' => 'integer',
        'last_raised_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }

    public function share()
    {
        return $this->belongsTo(BodaRideShare::class, 'share_id');
    }
}
