<?php

declare(strict_types=1);

namespace App\Enums\Boda;

/** requested -> accepted -> arrived -> in_progress -> completed, or cancelled | no_rider. */
enum RideStatus: string
{
    case Requested = 'requested';
    case Accepted = 'accepted';
    case Arrived = 'arrived';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoRider = 'no_rider';

    /** Open for the passenger: matches boda_rides_one_open_per_passenger. */
    public const OPEN = ['requested', 'accepted', 'arrived', 'in_progress'];

    /** Open for the rider: matches boda_rides_one_open_per_rider. */
    public const RIDER_OPEN = ['accepted', 'arrived', 'in_progress'];

    /** The passenger may cancel in these. */
    public const PASSENGER_CANCELLABLE = ['requested', 'accepted', 'arrived'];

    /** The rider may hand the ride back in these. */
    public const RIDER_CANCELLABLE = ['accepted', 'arrived'];

    public function isOpen(): bool
    {
        return in_array($this->value, self::OPEN, true);
    }

    public function isActiveForRider(): bool
    {
        return in_array($this->value, self::RIDER_OPEN, true);
    }

    public function passengerCanCancel(): bool
    {
        return in_array($this->value, self::PASSENGER_CANCELLABLE, true);
    }

    public function riderCanCancel(): bool
    {
        return in_array($this->value, self::RIDER_CANCELLABLE, true);
    }

    public function isFinal(): bool
    {
        return ! $this->isOpen();
    }
}
