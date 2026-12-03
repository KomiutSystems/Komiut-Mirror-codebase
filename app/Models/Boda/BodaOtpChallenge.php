<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** One SMS code sent. Only its HMAC is stored. Rows double as the rate-limit ledger. */
class BodaOtpChallenge extends Model
{
    use StampsBrand;

    public const UPDATED_AT = null;

    protected $table = 'boda_otp_challenges';

    protected $fillable = ['brand', 'phone', 'code_hmac', 'expires_at', 'attempts', 'consumed_at', 'ip', 'device_id'];

    protected $hidden = ['code_hmac'];

    protected $casts = [
        'expires_at' => 'datetime',
        'attempts' => 'integer',
        'consumed_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
