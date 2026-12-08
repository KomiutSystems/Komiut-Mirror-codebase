<?php

declare(strict_types=1);

namespace App\Services\Boda\Safety;

use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRideShare;
use App\Models\User;
use App\Services\Boda\Presence;

/** The public view of a share link: rider first name, plate, bike, live position, pickup and drop-off. Nothing else. */
final class TripTrack
{
    public const TOKEN = '/^[A-Za-z0-9_-]{43}$/';

    /** @return array<string, mixed>|null null: no such link (or another brand's host) */
    public function view(string $token, ?string $hostBrand): ?array
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $share = BodaRideShare::where('token_hash', hash('sha256', $token))->first();
        if ($share === null || ($hostBrand !== null && $hostBrand !== $share->brand)) {
            return null;
        }

        $ride = BodaRide::find($share->ride_id);
        if ($ride === null || ! $ride->status->isOpen()
            || ($share->side === TripShares::RIDER && (int) $ride->rider_id !== (int) $share->rider_id)) {
            return ['status' => 'ended'];
        }

        $onTrip = in_array($ride->status->value, RideStatus::RIDER_OPEN, true);
        $rider = $onTrip && $ride->rider_id !== null ? BodaRider::with('presence')->find($ride->rider_id) : null;
        $p = $rider !== null ? app(Presence::class)->live($rider) : null;

        return [
            'status' => 'live',
            'ride_status' => $ride->status->value,
            'rider' => $rider === null ? null : [
                'first_name' => $this->firstName((int) $rider->user_id),
                'plate' => $rider->plate,
                'bike' => ['make' => $rider->bike_make, 'model' => $rider->bike_model, 'color' => $rider->bike_color],
            ],
            'position' => $p === null || $p->latitude === null || $p->longitude === null ? null : [
                'lat' => (float) $p->latitude,
                'lng' => (float) $p->longitude,
                'heading' => (int) $p->heading,
                'recorded_at' => $p->recorded_at?->copy()->utc()->toIso8601String(),
            ],
            'pickup' => ['lat' => (float) $ride->pickup_latitude, 'lng' => (float) $ride->pickup_longitude, 'address' => $ride->pickup_address],
            'dropoff' => ['lat' => (float) $ride->dropoff_latitude, 'lng' => (float) $ride->dropoff_longitude, 'address' => $ride->dropoff_address],
        ];
    }

    /** The brand a valid link belongs to, for the page's title. */
    public function brandOf(string $token): ?string
    {
        return preg_match(self::TOKEN, $token) === 1 ? BodaRideShare::where('token_hash', hash('sha256', $token))->value('brand') : null;
    }

    private function firstName(int $userId): ?string
    {
        // First word only: a firstname column sometimes holds the full name.
        $first = trim((string) User::withoutGlobalScopes()->whereKey($userId)->value('firstname'));

        return $first !== '' ? (string) strtok($first, ' ') : null;
    }
}
