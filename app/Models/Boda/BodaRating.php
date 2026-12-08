<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

class BodaRating extends Model
{
    use StampsBrand;

    public const UPDATED_AT = null;

    public const PASSENGER = 'passenger';

    public const RIDER = 'rider';

    /** What a passenger may tick on a rating below 4 stars, in display order. */
    public const PASSENGER_TAGS = ['unsafe_riding', 'no_helmet', 'overcharged', 'rude', 'late'];

    protected $table = 'boda_ratings';

    protected $fillable = ['brand', 'ride_id', 'rater', 'stars', 'comment', 'tags'];

    protected $casts = [
        'ride_id' => 'integer',
        'stars' => 'integer',
        'tags' => 'array',
    ];

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }
}
