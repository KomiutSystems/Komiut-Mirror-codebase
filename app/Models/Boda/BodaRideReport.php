<?php

declare(strict_types=1);

namespace App\Models\Boda;

use Illuminate\Database\Eloquent\Model;

/** A problem a passenger reported on their ride. One unresolved row per (ride, side, reason). */
class BodaRideReport extends Model
{
    use StampsBrand;

    public const REASONS = ['paid_more_than_fare', 'unsafe', 'lost_item', 'other'];

    public const STATUSES = ['open', 'in_review', 'resolved'];

    public const OPEN = 'open';

    public const IN_REVIEW = 'in_review';

    public const RESOLVED = 'resolved';

    public const PASSENGER = 'passenger';

    protected $table = 'boda_ride_reports';

    protected $fillable = [
        'brand', 'ride_id', 'reporter_id', 'side', 'reason', 'note', 'status',
        'resolved_at', 'resolved_by', 'resolution_note',
    ];

    protected $casts = [
        'ride_id' => 'integer',
        'reporter_id' => 'integer',
        'resolved_by' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function ride()
    {
        return $this->belongsTo(BodaRide::class, 'ride_id');
    }

    /** @return array{id: int, ride_id: int, reason: string, note: ?string, status: string, created_at: ?string} */
    public function view(): array
    {
        return [
            'id' => (int) $this->id,
            'ride_id' => (int) $this->ride_id,
            'reason' => $this->reason,
            'note' => $this->note,
            'status' => $this->status,
            'created_at' => $this->created_at?->copy()->utc()->toIso8601String(),
        ];
    }
}
