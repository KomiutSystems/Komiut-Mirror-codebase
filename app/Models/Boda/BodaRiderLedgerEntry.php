<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** + the platform owes the rider, - the rider owes the platform. Append-only. */
class BodaRiderLedgerEntry extends Model
{
    use StampsBrand;

    public const UPDATED_AT = null;

    public const CASH_COMMISSION = 'cash_commission';

    public const PAYOUT = 'payout';

    public const ADJUSTMENT = 'adjustment';

    /** The rider paid Komiut's fee by M-Pesa: +amount, reference commission_payment:{payment id}. */
    public const COMMISSION_PAYMENT = 'commission_payment';

    protected $table = 'boda_rider_ledger';

    protected $fillable = ['brand', 'rider_id', 'ride_id', 'kind', 'amount', 'reference', 'note', 'created_by'];

    protected $casts = [
        'rider_id' => 'integer',
        'ride_id' => 'integer',
        'amount' => 'float',
        'created_by' => 'integer',
    ];

    public function rider()
    {
        return $this->belongsTo(BodaRider::class, 'rider_id');
    }

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }
}
