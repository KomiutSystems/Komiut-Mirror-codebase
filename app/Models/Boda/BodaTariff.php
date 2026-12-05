<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

class BodaTariff extends Model
{
    use StampsBrand;

    protected $table = 'boda_tariffs';

    protected $fillable = [
        'brand', 'class', 'base_fare', 'per_km', 'per_minute', 'minimum_fare',
        'commission_percent', 'commission_daily_cap', 'search_radius_km', 'offer_seconds', 'updated_by',
    ];

    protected $casts = [
        'base_fare' => 'float',
        'per_km' => 'float',
        'per_minute' => 'float',
        'minimum_fare' => 'float',
        'commission_percent' => 'float',
        'commission_daily_cap' => 'float',
        'search_radius_km' => 'float',
        'offer_seconds' => 'integer',
        'updated_by' => 'integer',
    ];
}
