<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** A live trip link: looked up by sha256 of the token; the encrypted copy lets a repeat return the same link. */
class BodaRideShare extends Model
{
    use StampsBrand;

    protected $table = 'boda_ride_shares';

    protected $fillable = ['brand', 'ride_id', 'side', 'user_id', 'rider_id', 'token_hash', 'token_encrypted'];

    protected $hidden = ['token_hash', 'token_encrypted'];

    protected $casts = [
        'ride_id' => 'integer',
        'user_id' => 'integer',
        'rider_id' => 'integer',
        'token_encrypted' => 'encrypted',
    ];

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }
}
