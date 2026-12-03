<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** Append-only log of tariff edits. */
class BodaTariffChange extends Model
{
    use StampsBrand;

    public const UPDATED_AT = null;

    protected $table = 'boda_tariff_changes';

    protected $fillable = ['tariff_id', 'brand', 'class', 'before', 'after', 'user_id'];

    protected $casts = [
        'tariff_id' => 'integer',
        'user_id' => 'integer',
        'before' => 'array',
        'after' => 'array',
    ];
}
