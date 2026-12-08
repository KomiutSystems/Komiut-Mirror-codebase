<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\NotificationType;
use App\Events\Boda\BodaPassengerRideEvent;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Lang;

/** The passenger's typed push and passenger-channel broadcast for one ride transition. */
final class PassengerUpdates
{
    public const TYPES = ['ride_accepted', 'rider_arrived', 'ride_started', 'ride_completed', 'rider_handed_back', 'ride_no_rider'];

    private const TTL_MINUTES = [
        'ride_accepted' => 5,
        'rider_arrived' => 5,
        'ride_started' => 5,
        'rider_handed_back' => 5,
        'ride_no_rider' => 15,
        'ride_completed' => 60,
    ];

    public function __construct(private readonly NotificationService $notifications) {}

    /** After commit only. Never throws. $variant 'support' picks the support copy for ride_completed. */
    public function send(BodaRide $ride, string $type, ?BodaRider $rider = null, ?string $variant = null): void
    {
        try {
            BodaPassengerRideEvent::dispatch((int) $ride->id, $type, RideView::forPassenger($ride));
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            $user = User::find($ride->passenger_id);
            if ($user === null) {
                return;
            }

            $rider?->loadMissing('user');
            $name = trim((string) ($rider?->user?->firstname ?? ''));
            $params = [
                'plate' => (string) ($rider?->plate ?? ''),
                'name' => $name,
                'fare' => number_format((float) $ride->fare),
            ];

            $prefix = 'notifications.boda.passenger.'.$type;
            $titleKey = $prefix.'.title';
            $bodyKey = match (true) {
                $variant === 'support' => $prefix.'.body_support',
                $name === '' && Lang::has($prefix.'.body_no_name', 'en') => $prefix.'.body_no_name',
                default => $prefix.'.body',
            };

            $this->notifications->dispatch(
                $user, NotificationType::Ride,
                (string) __($titleKey, $params, 'en'), (string) __($bodyKey, $params, 'en'),
                (string) $ride->id, null, ['database', 'broadcast', 'fcm'],
                titleKey: $titleKey, messageKey: $bodyKey, params: $params,
                push: new PushPayload(
                    type: $type,
                    data: ['referenceId' => (string) $ride->id],
                    audience: 'passenger',
                    urgent: $type !== 'ride_completed',
                    expiresAt: CarbonImmutable::now()->addMinutes(self::TTL_MINUTES[$type]),
                    collapseKey: 'boda_ride_'.$ride->id,
                    notificationTag: 'boda_ride_'.$ride->id,
                    // Rider and transition time: a re-accept after a hand-back is a new push, a retry is not.
                    dedupeKey: 'boda_passenger:'.$type.':'.$ride->id.':'.($ride->rider_id ?? $rider?->id ?? 0).':'.($ride->updated_at?->getTimestamp() ?? 0),
                ),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
