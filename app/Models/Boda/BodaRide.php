<?php

declare(strict_types=1);

namespace App\Models\Boda;

use App\Enums\Boda\RideClass;
use App\Enums\Boda\RidePayment;
use App\Enums\Boda\RideStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class BodaRide extends Model
{
    use StampsBrand;

    protected $table = 'boda_rides';

    protected $fillable = [
        'brand', 'class', 'passenger_id', 'rider_id', 'status',
        'pickup_latitude', 'pickup_longitude', 'pickup_address',
        'dropoff_latitude', 'dropoff_longitude', 'dropoff_address',
        'distance_km', 'duration_minutes', 'fare', 'commission', 'commission_percent',
        'commission_daily_cap', 'commission_ceiling',
        'payment_method', 'paid_at', 'wallet_transaction_id',
        'cancelled_by', 'cancellation_reason',
        'requested_at', 'dispatch_deadline', 'accepted_at', 'arrived_at',
        'started_at', 'completed_at', 'cancelled_at',
    ];

    protected $casts = [
        'class' => RideClass::class,
        'status' => RideStatus::class,
        'payment_method' => RidePayment::class,
        'passenger_id' => 'integer',
        'rider_id' => 'integer',
        'pickup_latitude' => 'float',
        'pickup_longitude' => 'float',
        'dropoff_latitude' => 'float',
        'dropoff_longitude' => 'float',
        'distance_km' => 'float',
        'duration_minutes' => 'integer',
        'fare' => 'float',
        'commission' => 'float',
        'commission_percent' => 'float',
        'commission_daily_cap' => 'float',
        'commission_ceiling' => 'float',
        'wallet_transaction_id' => 'integer',
        'paid_at' => 'datetime',
        'requested_at' => 'datetime',
        'dispatch_deadline' => 'datetime',
        'accepted_at' => 'datetime',
        'arrived_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function passenger()
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function rider()
    {
        return $this->belongsTo(BodaRider::class, 'rider_id');
    }

    public function offers()
    {
        return $this->hasMany(BodaRideOffer::class, 'ride_id');
    }

    public function ratings()
    {
        return $this->hasMany(BodaRating::class, 'ride_id');
    }

    /** The passenger's own rating of this ride. */
    public function passengerRating()
    {
        return $this->hasOne(BodaRating::class, 'ride_id')->where('rater', BodaRating::PASSENGER);
    }

    public function reports()
    {
        return $this->hasMany(BodaRideReport::class, 'ride_id');
    }

    public function passengerReports()
    {
        return $this->hasMany(BodaRideReport::class, 'ride_id')->where('side', BodaRideReport::PASSENGER)->orderBy('id');
    }

    public function shares()
    {
        return $this->hasMany(BodaRideShare::class, 'ride_id');
    }

    public function sosAlerts()
    {
        return $this->hasMany(BodaRideSos::class, 'ride_id');
    }
}
