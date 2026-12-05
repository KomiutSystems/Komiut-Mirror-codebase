<?php

declare(strict_types=1);

namespace App\Models\Boda;

use App\Enums\Boda\OfferStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class BodaRideOffer extends Model
{
    use StampsBrand;

    public $timestamps = false;

    protected $table = 'boda_ride_offers';

    protected $fillable = [
        'brand', 'ride_id', 'rider_id', 'status', 'distance_km', 'commission', 'offered_at', 'expires_at', 'responded_at',
    ];

    protected $casts = [
        'ride_id' => 'integer',
        'rider_id' => 'integer',
        'status' => OfferStatus::class,
        'distance_km' => 'float',
        'commission' => 'float',
        'offered_at' => 'datetime',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
    ];

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }

    public function rider()
    {
        return $this->belongsTo(BodaRider::class, 'rider_id');
    }

    /** Pending and not yet past expires_at. */
    public function isLive(): bool
    {
        return $this->status === OfferStatus::Pending
            && $this->expires_at !== null
            && $this->expires_at->gte(now());
    }

    /**
     * Expire every overdue pending offer. SKIP LOCKED: rows another transaction
     * holds are its to settle, so this never waits and never deadlocks.
     */
    public static function expireOverdue(): int
    {
        $now = now();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return DB::table('boda_ride_offers')
                ->where('status', OfferStatus::Pending->value)
                ->where('expires_at', '<', $now)
                ->update(['status' => OfferStatus::Expired->value, 'responded_at' => $now]);
        }

        return DB::update(
            'UPDATE boda_ride_offers SET status = ?, responded_at = ? WHERE id IN ('
            .'SELECT id FROM boda_ride_offers WHERE status = ? AND expires_at < ? FOR UPDATE SKIP LOCKED)',
            [OfferStatus::Expired->value, $now, OfferStatus::Pending->value, $now],
        );
    }
}
