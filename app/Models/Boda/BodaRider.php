<?php

declare(strict_types=1);

namespace App\Models\Boda;

use App\Enums\Boda\RideClass;
use App\Enums\Boda\RiderStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/** A user's rider profile. users.type is untouched: a rider is also a passenger. */
class BodaRider extends Model
{
    use StampsBrand;

    protected $table = 'boda_riders';

    protected $fillable = [
        'user_id', 'brand', 'class', 'plate', 'bike_make', 'bike_model', 'bike_color',
        'licence_number', 'national_id', 'national_id_hmac', 'status', 'status_reason', 'approved_at', 'approved_by',
        'rating_sum', 'rating_count', 'colour', 'application_id',
        'licence_expires_on', 'licence_verified_at', 'insurer', 'insurance_number', 'insurance_expires_on', 'insurance_verified_at',
    ];

    protected $hidden = ['national_id', 'national_id_hmac', 'licence_number'];

    /** missingForRide() keys, in this order. */
    public const MISSING_KEYS = ['not_approved', 'licence', 'licence_expired', 'insurance', 'insurance_expired'];

    protected $casts = [
        'user_id' => 'integer',
        'class' => RideClass::class,
        'status' => RiderStatus::class,
        'approved_at' => 'datetime',
        'intro_seen_at' => 'datetime',
        'approved_by' => 'integer',
        'rating_sum' => 'integer',
        'rating_count' => 'integer',
        'national_id' => 'encrypted',
        'licence_expires_on' => 'date',
        'licence_verified_at' => 'datetime',
        'insurance_expires_on' => 'date',
        'insurance_verified_at' => 'datetime',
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

    public function application()
    {
        return $this->belongsTo(BodaApplication::class, 'application_id');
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

    /** Approved, both documents verified and in date (Nairobi). Enforced on online, matching, accept and the sweep. */
    public function readyToRide(): bool
    {
        return $this->missingForRide() === [];
    }

    /**
     * What stops this rider riding: subset of MISSING_KEYS. licence/insurance =
     * not verified (or no expiry); *_expired = expiry before today in Nairobi.
     *
     * @return list<string>
     */
    public function missingForRide(): array
    {
        $today = self::today();
        $out = [];
        if (! $this->isApproved()) {
            $out[] = 'not_approved';
        }
        foreach (['licence', 'insurance'] as $doc) {
            $verified = $this->getAttribute($doc.'_verified_at');
            $expires = $this->getAttribute($doc.'_expires_on');
            if ($verified === null || $expires === null) {
                $out[] = $doc;
            } elseif ($expires->toDateString() < $today) {
                $out[] = $doc.'_expired';
            }
        }

        return $out;
    }

    /** Today's date in Nairobi, Y-m-d: the expiry cut-off everywhere. */
    public static function today(): string
    {
        return now('Africa/Nairobi')->toDateString();
    }

    /**
     * Restrict a query on boda_riders (aliased $alias) to riders ready to ride, in SQL.
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder<self>  $query
     */
    public static function whereReadyToRide($query, string $alias = 'boda_riders')
    {
        $today = self::today();

        return $query->where($alias.'.status', RiderStatus::Approved->value)
            ->whereNotNull($alias.'.licence_verified_at')
            ->whereNotNull($alias.'.insurance_verified_at')
            ->where($alias.'.licence_expires_on', '>=', $today)
            ->where($alias.'.insurance_expires_on', '>=', $today);
    }

    /**
     * The opposite of whereReadyToRide (nulls count as not ready).
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder<self>  $query
     */
    public static function whereNotReadyToRide($query, string $alias = 'boda_riders')
    {
        $today = self::today();

        return $query->where(fn ($q) => $q->where($alias.'.status', '!=', RiderStatus::Approved->value)
            ->orWhereNull($alias.'.licence_verified_at')
            ->orWhereNull($alias.'.insurance_verified_at')
            ->orWhereNull($alias.'.licence_expires_on')
            ->orWhereNull($alias.'.insurance_expires_on')
            ->orWhere($alias.'.licence_expires_on', '<', $today)
            ->orWhere($alias.'.insurance_expires_on', '<', $today));
    }

    /** $rider->rating_average: mean stars to 2dp, null before the first rating. */
    protected function ratingAverage(): Attribute
    {
        return Attribute::get(fn (): ?float => (int) $this->rating_count > 0
            ? round((int) $this->rating_sum / (int) $this->rating_count, 2)
            : null);
    }
}
