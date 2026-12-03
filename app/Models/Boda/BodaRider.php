<?php

declare(strict_types=1);

namespace App\Models\Boda;

use App\Enums\Boda\RideClass;
use App\Enums\Boda\RiderStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/** A user's rider profile. users.type is untouched: a rider is also a passenger. */
class BodaRider extends Model
{
    use StampsBrand;

    protected $table = 'boda_riders';

    protected $fillable = [
        'user_id', 'brand', 'class', 'plate', 'bike_make', 'bike_model', 'bike_color',
        'licence_number', 'national_id', 'status', 'status_reason', 'approved_at', 'approved_by',
        'rating_sum', 'rating_count',
    ];

    protected $hidden = ['national_id', 'licence_number'];

    protected $casts = [
        'user_id' => 'integer',
        'class' => RideClass::class,
        'status' => RiderStatus::class,
        'approved_at' => 'datetime',
        'approved_by' => 'integer',
        'rating_sum' => 'integer',
        'rating_count' => 'integer',
    ];

    /** Uppercase alphanumerics: "kmca 123a" and "KMCA-123A" are one plate. */
    public static function normalisePlate(string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function presence()
    {
        return $this->hasOne(BodaRiderPresence::class, 'rider_id');
    }

    public function rides()
    {
        return $this->hasMany(BodaRide::class, 'rider_id');
    }

    public function offers()
    {
        return $this->hasMany(BodaRideOffer::class, 'rider_id');
    }

    public function ledger()
    {
        return $this->hasMany(BodaRiderLedgerEntry::class, 'rider_id');
    }

    public function isApproved(): bool
    {
        return $this->status === RiderStatus::Approved;
    }

    /** $rider->rating_average: mean stars to 2dp, null before the first rating. */
    protected function ratingAverage(): Attribute
    {
        return Attribute::get(fn (): ?float => (int) $this->rating_count > 0
            ? round((int) $this->rating_sum / (int) $this->rating_count, 2)
            : null);
    }
}
