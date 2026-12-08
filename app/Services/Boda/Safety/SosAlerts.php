<?php

declare(strict_types=1);

namespace App\Services\Boda\Safety;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideShare;
use App\Models\Boda\BodaRideSos;
use App\Models\PlatformNotification;
use App\Models\User;
use App\Services\Boda\DispatchResult;
use App\Services\Boda\OfferTransitions;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** An SOS: one open row per (ride, side, raiser), operations alerted first, then every contact texted the link. */
final class SosAlerts
{
    public function __construct(
        private readonly TripShares $shares,
        private readonly SafetyTexts $texts,
    ) {}

    /** @param  list<string>  $allowed */
    public function raise(BodaRide $ride, string $side, User $user, ?int $riderId, float $lat, float $lng, ?float $accuracy, string $locale, array $allowed, string $refusal): DispatchResult
    {
        $run = fn (): array|DispatchResult => DB::transaction(function () use ($ride, $side, $user, $riderId, $lat, $lng, $accuracy, $allowed, $refusal): array|DispatchResult {
            OfferTransitions::lockRide((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->first();
            if (($refused = TripShares::refuse($fresh, $side, (int) $user->id, $riderId, $allowed, $refusal)) !== null) {
                return $refused;
            }

            $sos = BodaRideSos::where('ride_id', $fresh->id)->where('side', $side)->where('user_id', $user->id)
                ->where('status', BodaRideSos::OPEN)->lockForUpdate()->first();
            if ($sos !== null) {
                $sos->forceFill([
                    // After a hand-back the passenger's emergency is on the new rider's bike.
                    'rider_id' => $fresh->rider_id,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'accuracy_m' => $accuracy,
                    'last_raised_at' => now(),
                    'raised_count' => (int) $sos->raised_count + 1,
                ]);
            } else {
                $sos = new BodaRideSos([
                    'brand' => $fresh->brand,
                    'ride_id' => $fresh->id,
                    'side' => $side,
                    'user_id' => $user->id,
                    'rider_id' => $fresh->rider_id,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'accuracy_m' => $accuracy,
                    'status' => BodaRideSos::OPEN,
                    'raised_count' => 1,
                    'last_raised_at' => now(),
                ]);
            }

            [$share, $token] = $this->shares->ensure($fresh, $side, (int) $user->id, $riderId);
            $sos->share_id = (int) $share->id;
            $sos->save();

            return [$sos, $share, $token, $fresh];
        });

        try {
            $out = $run();
        } catch (UniqueConstraintViolationException) {
            // A concurrent first SOS or share won: run again, which updates it. Never reported (bindings in the message).
            $out = $run();
        }
        if ($out instanceof DispatchResult) {
            return $out;
        }
        /** @var BodaRideSos $sos */
        /** @var BodaRideShare $share */
        [$sos, $share, $token, $fresh] = $out;

        $this->alertOperations($sos, $fresh, $side);

        $contacts = TripShares::contacts((int) $user->id, null);
        $url = TripShares::url($fresh, $token);
        $this->texts->deliver('sos', $sos, $fresh, $side, (int) $user->id, $contacts,
            TripShares::message('sos', $fresh, $user, $url, $locale));

        return DispatchResult::ok(['sos' => ['id' => (int) $sos->id, 'share' => ['url' => $url]] + $this->texts->summary($sos, $contacts, (int) $user->id)]);
    }

    public function resolve(BodaRideSos $sos, int $staffId, ?string $note): BodaRideSos
    {
        return DB::transaction(function () use ($sos, $staffId, $note): BodaRideSos {
            $locked = BodaRideSos::whereKey($sos->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BodaRideSos::RESOLVED) {
                return $locked;
            }
            $locked->forceFill([
                'status' => BodaRideSos::RESOLVED,
                'resolved_at' => now(),
                'resolved_by' => $staffId,
                'resolution_note' => $note,
            ])->save();
            // Every alert of this SOS: a raise after the dedupe window opened a new one.
            PlatformNotification::where('dedupe_key', self::dedupeKey($locked))->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'resolved_by' => $staffId]);

            return $locked;
        });
    }

    private static function dedupeKey(BodaRideSos $sos): string
    {
        return 'boda.sos:'.$sos->id;
    }

    /** After commit, before any text. No coordinates or phones in the event: the location is on the SOS row. */
    private function alertOperations(BodaRideSos $sos, BodaRide $ride, string $side): void
    {
        try {
            $n = app(PlatformNotifier::class)->dispatch(new PlatformEvent(
                event: 'boda.sos',
                severity: 'critical',
                class: 'alert',
                title: 'Boda SOS',
                summary: "SOS on boda ride #{$ride->id} ({$side}). Open the SOS queue.",
                brand: $ride->brand,
                subject: ['type' => 'boda_ride', 'id' => (string) $ride->id],
                data: ['ride_id' => (int) $ride->id, 'sos_id' => (int) $sos->id, 'side' => $side, 'raised_count' => (int) $sos->raised_count],
                dedupeKey: self::dedupeKey($sos),
                windowMinutes: 120,
            ));
            if ((int) $sos->platform_notification_id !== (int) $n->id) {
                BodaRideSos::whereKey($sos->id)->update(['platform_notification_id' => $n->id]);
                $sos->platform_notification_id = (int) $n->id;
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
