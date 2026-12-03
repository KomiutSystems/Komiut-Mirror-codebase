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

    protected $table = 'boda_ratings';

    protected $fillable = ['brand', 'ride_id', 'rater', 'stars', 'comment'];

    protected $casts = [
        'ride_id' => 'integer',
        'stars' => 'integer',
    ];

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }
}
