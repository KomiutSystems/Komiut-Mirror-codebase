<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** One safety SMS attempt (sending, sent or failed). No phone number. Also the cap ledger. */
class BodaSafetyText extends Model
{
    use StampsBrand;

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected $table = 'boda_safety_texts';

    protected $fillable = ['brand', 'user_id', 'ride_id', 'side', 'kind', 'share_id', 'sos_id', 'contact_id', 'status'];

    protected $casts = [
        'user_id' => 'integer',
        'ride_id' => 'integer',
        'share_id' => 'integer',
        'sos_id' => 'integer',
        'contact_id' => 'integer',
    ];
}
