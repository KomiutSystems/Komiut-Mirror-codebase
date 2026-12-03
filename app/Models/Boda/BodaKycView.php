<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** A staff member opened one KYC image. */
class BodaKycView extends Model
{
    public $timestamps = false;

    protected $table = 'boda_kyc_views';

    protected $fillable = ['staff_user_id', 'application_id', 'item_key', 'ip', 'user_agent', 'viewed_at'];

    protected $casts = [
        'staff_user_id' => 'integer',
        'viewed_at' => 'datetime',
    ];
}
