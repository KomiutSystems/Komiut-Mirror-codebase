<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** A rider paying Komiut's fee. Statuses are the wallet top-up's. */
class BodaCommissionPayment extends Model
{
    use StampsBrand;

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const TIMED_OUT = 'timed_out';

    public const STK = 'stk';

    public const PAYBILL = 'paybill';

    protected $fillable = [
        'brand', 'rider_id', 'amount_cents', 'phone', 'via', 'status', 'failure', 'short_code',
        'rail_reference', 'callback_nonce', 'mpesa_receipt', 'idempotency_key', 'ledger_id', 'checks', 'next_check_at', 'answered_at', 'paid_at', 'completed_at', 'manual',
    ];

    protected $hidden = ['callback_nonce', 'idempotency_key'];

    protected $casts = [
        'rider_id' => 'integer',
        'amount_cents' => 'integer',
        'ledger_id' => 'integer',
        'checks' => 'integer',
        'next_check_at' => 'datetime',
        'answered_at' => 'datetime',
        'paid_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function rider()
    {
        return $this->belongsTo(BodaRider::class, 'rider_id');
    }

    public function isSettled(): bool
    {
        return $this->ledger_id !== null;
    }
}
