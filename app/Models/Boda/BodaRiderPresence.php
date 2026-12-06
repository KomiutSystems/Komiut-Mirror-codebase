<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** One hot row per rider, overwritten by every ping. */
class BodaRiderPresence extends Model
{
    use StampsBrand;

    public const CREATED_AT = null;

    protected $table = 'boda_rider_presence';

    protected $primaryKey = 'rider_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = ['rider_id', 'brand', 'online', 'latitude', 'longitude', 'heading', 'recorded_at', 'online_since', 'offline_reason'];

    protected $casts = [
        'rider_id' => 'integer',
        'online' => 'boolean',
        'latitude' => 'float',
        'longitude' => 'float',
        'heading' => 'integer',
        'recorded_at' => 'datetime',
        'online_since' => 'datetime',
    ];

    public function rider()
    {
        return $this->belongsTo(BodaRider::class, 'rider_id');
    }
}
