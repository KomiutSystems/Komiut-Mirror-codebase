<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RidePayment;
use App\Enums\Boda\RideStatus;
use App\Enums\NotificationType;
use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRideUpdated;
use App\Jobs\AdvanceBodaDispatch;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use App\Services\Notifications\DeliveryCondition;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\PushPayload;
use App\Services\Routing\Point;
use App\Services\Routing\Router;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Boda dispatch: one ride offered to one rider at a time, in DispatchOrder.
 *
 * Rules that keep it correct under races:
 * - every path that touches a ride or its offers takes the ride's
 *   pg_advisory_xact_lock first, so lock order is always ride -> rows;
 * - unique violations are caught OUTSIDE a (nested) DB::transaction, never
 *   inside one: Postgres aborts the transaction on the violation;
 * - times are PHP-bound, never SQL now(), so tests can travel;
 * - side effects (broadcasts, notifications, jobs) run after commit.
 */
final class Dispatcher
{
    public function __construct(
        private readonly Pricing $pricing,
        private readonly Tariffs $tariffs,
        private readonly Presence $presence,
        private readonly RiderLedger $ledger,
        private readonly NotificationService $notifications,
        private readonly CommissionPolicy $commissions,
        private readonly DispatchOrder $order,
        private readonly Router $router,
    ) {}

    /**
     * A passenger asks for a ride. $trip: pickup_latitude, pickup_longitude,
     * pickup_address?, dropoff_latitude, dropoff_longitude, dropoff_address?,
     * payment_method? (cash), class? (boda). Brand is the request Context's, never the body's.
     *
     * @param  array<string, mixed>  $trip
     */
    public function request(User $passenger, array $trip, ?float $expectedFare = null): DispatchResult
    {
        $brand = (string) (Context::get('brand') ?? '');
        if ($brand === '') {
            return DispatchResult::refused(422, 'We could not tell which app this request came from.', 'no_brand');
        }

        $class = RideClass::tryFrom((string) ($trip['class'] ?? RideClass::Boda->value));
        if ($class === null) {
            return DispatchResult::refused(422, 'That ride type is not available.', 'class_unavailable');
        }

        $payment = RidePayment::tryFrom((string) ($trip['payment_method'] ?? RidePayment::Cash->value));
        if ($payment === null) {
            return DispatchResult::refused(422, 'Boda fares are paid to the rider directly.', 'payment_unsupported');
        }

        $pLat = (float) $trip['pickup_latitude'];
        $pLng = (float) $trip['pickup_longitude'];
        $dLat = (float) $trip['dropoff_latitude'];
        $dLng = (float) $trip['dropoff_longitude'];

        // The same road the quote priced: ResilientRouter's cache answers for the same coordinates, router up or down.
        $route = config('boda.fare_distance', 'straight') === 'road' ? $this->router->route(new Point($pLat, $pLng), new Point($dLat, $dLng)) : null;
        $quote = $this->pricing->quote($pLat, $pLng, $dLat, $dLng, $brand, $class, $route);

        if ($expectedFare !== null && abs($expectedFare - $quote['fare']) >= 0.005) {
            return DispatchResult::refused(409, 'The fare has changed. Please confirm the new price.', 'fare_changed', [
                'fare' => $quote['fare'],
                'quote' => $quote,
            ]);
        }

        $tariff = $this->tariffs->for($brand, $class);
        $candidates = $this->presence->nearestAvailable($brand, $class, $pLat, $pLng, $tariff['search_radius_km'], 1, [], (int) $passenger->id);

        if ($candidates === []) {
            $open = $this->openRideIdFor($passenger);
            if ($open !== null) {
                return $this->openRideExists($open);
            }

            return DispatchResult::refused(422, 'No riders are available near you right now. Please try again shortly.', 'no_riders_nearby');
        }

        $now = now();

        try {
            // Own transaction (a savepoint when nested) so the partial-unique
            // violation is caught out here, with the outer transaction intact.
            $ride = DB::transaction(fn (): BodaRide => BodaRide::create([
                'brand' => $brand,
                'class' => $class,
                'passenger_id' => $passenger->id,
                'status' => RideStatus::Requested,
                'pickup_latitude' => $pLat,
                'pickup_longitude' => $pLng,
                'pickup_address' => $this->text($trip['pickup_address'] ?? null, 255),
                'dropoff_latitude' => $dLat,
                'dropoff_longitude' => $dLng,
                'dropoff_address' => $this->text($trip['dropoff_address'] ?? null, 255),
                'distance_km' => $quote['distance_km'],
                'duration_minutes' => $quote['duration_minutes'],
                'fare' => $quote['fare'],
                // The policy the ride was priced under is the policy it is charged at.
                ...$this->commissions->freeze($tariff),
                'payment_method' => $payment,
                'requested_at' => $now,
                'dispatch_deadline' => $now->copy()->addMinutes($this->searchMinutes()),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->openRideExists($this->openRideIdFor($passenger));
        }

        try {
            $this->offerNext($ride);
        } catch (\Throwable $e) {
            report($e);   // the sweep and the polls pick it up
        }

        $ride->refresh();

        return DispatchResult::ok(['ride' => RideView::forPassenger($ride)], 201, $ride);
    }

    /**
     * Offer a requested ride to the next nearest rider, or end it as no_rider
     * once dispatch_deadline has passed. Idempotent: a live offer is returned
     * as it is. Returns the live pending offer, if any.
     */
    public function offerNext(BodaRide $ride): ?BodaRideOffer
    {
        BodaRideOffer::expireOverdue();

        $created = null;
        $ended = false;

        $live = DB::transaction(function () use ($ride, &$created, &$ended): ?BodaRideOffer {
            $this->lock((int) $ride->id);

            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->status !== RideStatus::Requested
                || ! User::whereKey($fresh->passenger_id)->where('status', true)->exists()) {
                return null;
            }

            $now = now();

            DB::table('boda_ride_offers')
                ->where('ride_id', $fresh->id)
                ->where('status', OfferStatus::Pending->value)
                ->where('expires_at', '<', $now)
                ->update(['status' => OfferStatus::Expired->value, 'responded_at' => $now]);

            $live = BodaRideOffer::where('ride_id', $fresh->id)
                ->where('status', OfferStatus::Pending->value)
                ->where('expires_at', '>=', $now)
                ->first();
            if ($live !== null) {
                return $live;
            }

            $tariff = $this->tariffs->for((string) $fresh->brand, $fresh->class);
            $offered = DB::table('boda_ride_offers')->where('ride_id', $fresh->id)->pluck('rider_id')->map(fn ($id): int => (int) $id)->all();

            // Worked out again for every offer, as riders move.
            $candidates = $this->order->rank($this->presence->nearestAvailable(
                (string) $fresh->brand,
                $fresh->class,
                $fresh->pickup_latitude,
                $fresh->pickup_longitude,
                $tariff['search_radius_km'],
                DispatchOrder::poolSize(),
                $offered,
                (int) $fresh->passenger_id,
            ));

            foreach ($candidates as $c) {
                // Matching can race an accept, suspension or offline request.
                // Skip locked candidates rather than retain locks in distance order.
                if (! $this->candidateStillAvailable((int) $c['rider_id'], $fresh)) {
                    continue;
                }
                $now = now();
                // ON CONFLICT DO NOTHING: a rider taken by a parallel offer is
                // skipped without aborting this transaction.
                $inserted = DB::table('boda_ride_offers')->insertOrIgnore([
                    'brand' => $fresh->brand,
                    'ride_id' => $fresh->id,
                    'rider_id' => $c['rider_id'],
                    'status' => OfferStatus::Pending->value,
                    'distance_km' => $c['distance_km'],
                    // A plain read of today's total: shown to the rider, frozen at accept.
                    'commission' => $this->commissions->preview($fresh, (int) $c['rider_id'], $now),
                    'offered_at' => $now,
                    'expires_at' => $now->copy()->addSeconds($tariff['offer_seconds']),
                ]);

                if ($inserted === 1) {
                    $created = BodaRideOffer::where('ride_id', $fresh->id)->where('rider_id', $c['rider_id'])->first();

                    return $created;
                }
            }

            if ($fresh->dispatch_deadline === null || $now->gte($fresh->dispatch_deadline)) {
                $ended = DB::table('boda_rides')
                    ->where('id', $fresh->id)
                    ->where('status', RideStatus::Requested->value)
                    ->update([
                        'status' => RideStatus::NoRider->value,
                        'cancelled_by' => 'system',
                        'cancellation_reason' => 'no_rider',
                        'cancelled_at' => $now,
                        'updated_at' => $now,
                    ]) === 1;
            }

            return null;
        });

        if ($created !== null) {
            $this->announceOffer($created);
        }

        if ($ended) {
            $this->changed((int) $ride->id, RideStatus::NoRider);
            $this->notify((int) $ride->passenger_id, 'No rider found', 'We could not find a rider for your trip. Please try again.', (int) $ride->id);
        }

        return $live;
    }

    /**
     * Self-healing for the polls: a requested ride with no live offer gets
     * offerNext now instead of waiting for the delayed job. Cheap otherwise.
     */
    public function healIfStalled(BodaRide $ride): BodaRide
    {
        if ($ride->status !== RideStatus::Requested || $this->hasLiveOffer((int) $ride->id)) {
            return $ride;
        }

        try {
            $this->offerNext($ride);
        } catch (\Throwable $e) {
            report($e);
        }

        return $ride->refresh();
    }

    /** The rider's live offer, with its ride. An overdue one moves its ride on. */
    public function currentOfferFor(BodaRider $rider): ?BodaRideOffer
    {
        $offer = BodaRideOffer::where('rider_id', $rider->id)
            ->where('status', OfferStatus::Pending->value)
            ->with('ride')
            ->orderByDesc('offered_at')
            ->first();

        if ($offer === null || $offer->ride === null) {
            return null;
        }

        if (! $offer->isLive()) {
            $this->healIfStalled($offer->ride);

            return null;
        }

        return $offer->ride->status === RideStatus::Requested ? $offer : null;
    }

    public function accept(BodaRider $rider, BodaRideOffer $offer): DispatchResult
    {
        if ((int) $offer->rider_id !== (int) $rider->id) {
            return DispatchResult::refused(404, 'That offer was not found.', 'not_found');
        }
        if (! $rider->isApproved()) {
            return DispatchResult::refused(403, 'Your rider account is not approved.', 'not_approved');
        }
        // Re-read: a document may have lapsed since the offer went out.
        $current = BodaRider::find($rider->id) ?? $rider;
        if (! $current->readyToRide()) {
            return DispatchResult::refused(403, 'Your licence and insurance must be verified and in date before you can ride.', 'not_ready_to_ride', ['missing' => $current->missingForRide()]);
        }

        try {
            $ride = DB::transaction(function () use ($rider, $offer): BodaRide|DispatchResult {
                $this->lock((int) $offer->ride_id);
                $requested = BodaRide::find($offer->ride_id);
                $current = BodaRider::whereKey($rider->id)->lockForUpdate()->first();
                $presence = BodaRiderPresence::where('rider_id', $rider->id)->sharedLock()->first();
                if ($requested === null || $requested->status !== RideStatus::Requested || $current === null
                    || $current->brand !== $requested->brand || $offer->brand !== $requested->brand
                    || $current->class !== $requested->class || $current->user_id !== $rider->user_id) {
                    throw new StaleTransition;
                }
                if (! $current->readyToRide()) {
                    return DispatchResult::refused(403, 'Your licence and insurance must be verified and in date before you can ride.', 'not_ready_to_ride', ['missing' => $current->missingForRide()]);
                }
                if (BodaRide::where('rider_id', $current->id)->whereIn('status', RideStatus::RIDER_OPEN)->exists()) {
                    return DispatchResult::refused(409, 'Finish your current ride before taking another.', 'already_on_a_ride');
                }
                // An offer made just before midnight: the day it was made for is now owed.
                if (CommissionPayments::gateOn((string) $current->brand)) {
                    $owed = $this->ledger->owedBefore((int) $current->id, CommissionPolicy::day(now()));
                    if ($owed['cents'] > 0) {
                        return DispatchResult::refused(403, 'Pay the fee for earlier days to take rides.', 'commission_unpaid', [
                            'amount' => CommissionPolicy::kes($owed['cents']), 'currency' => config('boda.currency', 'KES'), 'date' => $owed['date'],
                        ]);
                    }
                }
                if ($presence === null || ! $presence->online || $presence->brand !== $requested->brand
                    || ! User::whereKey($current->user_id)->where('status', true)->exists()
                    || ! User::whereKey($requested->passenger_id)->where('status', true)->exists()) {
                    throw new StaleTransition;
                }
                // A blocked lock may have consumed the whole offer window.
                $now = now();

                $took = DB::table('boda_ride_offers')
                    ->where('id', $offer->id)
                    ->where('rider_id', $rider->id)
                    ->where('status', OfferStatus::Pending->value)
                    ->where('expires_at', '>=', $now->format('Y-m-d H:i:s.u'))
                    ->update(['status' => OfferStatus::Accepted->value, 'responded_at' => $now]);
                if ($took !== 1) {
                    throw new StaleTransition;
                }

                // A rider already on a ride trips boda_rides_one_open_per_rider here.
                $assigned = DB::table('boda_rides')
                    ->where('id', $offer->ride_id)
                    ->where('status', RideStatus::Requested->value)
                    ->update([
                        'status' => RideStatus::Accepted->value,
                        'rider_id' => $rider->id,
                        'accepted_at' => $now,
                        // Never more than the rider was offered; an offer made before
                        // offers carried a commission gets today's preview instead.
                        'commission_ceiling' => $offer->commission
                            ?? $this->commissions->preview($requested, (int) $rider->id, $now),
                        'updated_at' => $now,
                    ]);
                if ($assigned !== 1) {
                    throw new StaleTransition;
                }

                return BodaRide::findOrFail($offer->ride_id);
            });
        } catch (StaleTransition) {
            return DispatchResult::refused(409, 'This ride is no longer available.', 'offer_gone');
        } catch (UniqueConstraintViolationException) {
            return DispatchResult::refused(409, 'Finish your current ride before taking another.', 'already_on_a_ride');
        }
        if ($ride instanceof DispatchResult) {
            return $ride;
        }

        $this->withdrawForRider($rider, 'assigned_elsewhere');
        $this->presence->rideAssigned((int) $rider->id, (int) $ride->id);
        $this->changed((int) $ride->id, RideStatus::Accepted);
        $rider->loadMissing('user');
        $this->notify(
            (int) $ride->passenger_id,
            // Plate in the title: NotificationService dedupes on title, and a re-dispatched ride gets a new rider.
            'Rider on the way: '.$rider->plate,
            trim(($rider->user?->firstname ?? 'Your rider').' on '.$rider->plate.' is coming to pick you up.'),
            (int) $ride->id,
        );

        return DispatchResult::ok(['ride' => RideView::forRider($ride)], 200, $ride);
    }

    public function decline(BodaRider $rider, BodaRideOffer $offer): DispatchResult
    {
        if ((int) $offer->rider_id !== (int) $rider->id) {
            return DispatchResult::refused(404, 'That offer was not found.', 'not_found');
        }

        DB::transaction(function () use ($rider, $offer): void {
            $this->lock((int) $offer->ride_id);
            DB::table('boda_ride_offers')
                ->where('id', $offer->id)
                ->where('rider_id', $rider->id)
                ->where('status', OfferStatus::Pending->value)
                ->update(['status' => OfferStatus::Declined->value, 'responded_at' => now()]);
        });

        $ride = BodaRide::find($offer->ride_id);
        if ($ride !== null) {
            try {
                $this->offerNext($ride);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return DispatchResult::ok(['declined' => true, 'offer_id' => (int) $offer->id], 200, $ride, $offer->refresh());
    }

    /** Allowed while requested, accepted or arrived. Repeating it is a 200. */
    public function cancelByPassenger(BodaRide $ride, ?string $reason = null): DispatchResult
    {
        $changed = false;

        $fresh = DB::transaction(function () use ($ride, $reason, &$changed): BodaRide {
            $this->lock((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if (! $fresh->status->passengerCanCancel()) {
                return $fresh;
            }

            $now = now();
            $fresh->forceFill([
                'status' => RideStatus::Cancelled,
                'cancelled_by' => 'passenger',
                'cancellation_reason' => $this->text($reason, 64),
                'cancelled_at' => $now,
            ])->save();
            $this->withdrawPending((int) $fresh->id, 'ride_cancelled');
            $changed = true;

            return $fresh;
        });

        if (! $changed) {
            if ($fresh->status === RideStatus::Cancelled && $fresh->cancelled_by === 'passenger') {
                return DispatchResult::ok(['ride' => RideView::forPassenger($fresh)], 200, $fresh);
            }
            if ($fresh->status === RideStatus::InProgress) {
                return DispatchResult::refused(409, 'Your ride has started, so it can no longer be cancelled.', 'ride_in_progress', [], $fresh);
            }

            return DispatchResult::refused(409, 'This ride is already closed.', 'ride_closed', ['status' => $fresh->status->value], $fresh);
        }

        $this->presence->rideReleased($fresh->rider_id !== null ? (int) $fresh->rider_id : null, (int) $fresh->id);
        $this->changed((int) $fresh->id, RideStatus::Cancelled);
        if ($fresh->rider_id !== null) {
            $this->notifyCancellation($fresh, 'The passenger cancelled the ride.', 'passenger');
        }

        return DispatchResult::ok(['ride' => RideView::forPassenger($fresh)], 200, $fresh);
    }

    /**
     * The rider hands the ride back (accepted or arrived): it returns to
     * requested with a fresh deadline and goes to the next rider, never this one.
     */
    public function cancelByRider(BodaRide $ride, BodaRider $rider, ?string $reason = null): DispatchResult
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            return DispatchResult::refused(404, 'That ride was not found.', 'not_found');
        }

        $changed = false;

        $fresh = DB::transaction(function () use ($ride, $rider, &$changed): BodaRide {
            $this->lock((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if ((int) $fresh->rider_id !== (int) $rider->id || ! $fresh->status->riderCanCancel()) {
                return $fresh;
            }

            $now = now();
            $fresh->forceFill([
                'status' => RideStatus::Requested,
                'rider_id' => null,
                'accepted_at' => null,
                'arrived_at' => null,
                'dispatch_deadline' => $now->copy()->addMinutes($this->searchMinutes()),
            ])->save();

            // The accepted offer stays on record (and keeps this rider excluded), marked withdrawn.
            app(OfferTransitions::class)->withdrawForRide((int) $fresh->id, 'rider_cancelled', (int) $rider->id, [OfferStatus::Accepted]);
            $changed = true;

            return $fresh;
        });

        if (! $changed) {
            if ((int) $fresh->rider_id !== (int) $rider->id) {
                return DispatchResult::refused(404, 'That ride was not found.', 'not_found');
            }
            if ($fresh->status === RideStatus::InProgress) {
                return DispatchResult::refused(409, 'You have started this ride. Complete it instead.', 'ride_in_progress', [], $fresh);
            }

            return DispatchResult::refused(409, 'This ride is already closed.', 'ride_closed', ['status' => $fresh->status->value], $fresh);
        }

        Log::info('boda.rider_cancelled', ['ride_id' => $fresh->id, 'rider_id' => $rider->id, 'reason' => $this->text($reason, 255)]);

        // From the committed hand-back, never re-read: the next rider may already hold it.
        $view = RideView::forRider($fresh);

        $this->presence->rideReleased((int) $rider->id, (int) $fresh->id);
        $this->changed((int) $fresh->id, RideStatus::Requested);
        $this->notify((int) $fresh->passenger_id, 'Finding you another rider ('.$rider->plate.' cancelled)', 'Your rider cancelled. We are finding you another one.', (int) $fresh->id);

        try {
            $this->offerNext($fresh);
        } catch (\Throwable $e) {
            report($e);
        }

        return DispatchResult::ok(['ride' => $view], 200, $fresh);
    }

    public function arrived(BodaRide $ride, BodaRider $rider): DispatchResult
    {
        return $this->transition($ride, $rider, RideStatus::Arrived, [RideStatus::Accepted]);
    }

    /** From arrived, or straight from accepted when the rider skipped "arrived". */
    public function start(BodaRide $ride, BodaRider $rider): DispatchResult
    {
        return $this->transition($ride, $rider, RideStatus::InProgress, [RideStatus::Accepted, RideStatus::Arrived]);
    }

    /** Cash: completing is the rider confirming payment. Commission is ledgered once. */
    public function complete(BodaRide $ride, BodaRider $rider): DispatchResult
    {
        return $this->transition($ride, $rider, RideStatus::Completed, [RideStatus::InProgress]);
    }

    /**
     * Ops or the sweep closes a ride. Default: anything not yet in progress.
     *
     * @param  array<int, string>  $from
     */
    public function cancelBySystem(BodaRide $ride, string $reason, array $from = RideStatus::PASSENGER_CANCELLABLE, bool $requireInactivePassenger = false): DispatchResult
    {
        $changed = false;

        $fresh = DB::transaction(function () use ($ride, $reason, $from, $requireInactivePassenger, &$changed): BodaRide {
            $this->lock((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if (! in_array($fresh->status->value, $from, true)) {
                return $fresh;
            }
            // A sweep candidate may have been reactivated while waiting for this ride.
            if ($requireInactivePassenger && User::whereKey($fresh->passenger_id)->where('status', true)->exists()) {
                return $fresh;
            }

            $fresh->forceFill([
                'status' => RideStatus::Cancelled,
                'cancelled_by' => 'system',
                'cancellation_reason' => $this->text($reason, 64),
                'cancelled_at' => now(),
            ])->save();
            $this->withdrawPending((int) $fresh->id, $reason === 'account_deleted' ? 'account_deleted' : 'system_cancelled');
            $changed = true;

            return $fresh;
        });

        if (! $changed) {
            return DispatchResult::refused(409, 'This ride can no longer be cancelled.', 'ride_closed', ['status' => $fresh->status->value], $fresh);
        }

        $this->presence->rideReleased($fresh->rider_id !== null ? (int) $fresh->rider_id : null, (int) $fresh->id);
        $this->changed((int) $fresh->id, RideStatus::Cancelled);
        $this->notify((int) $fresh->passenger_id, 'Ride cancelled', 'Your ride was cancelled.', (int) $fresh->id);
        if ($fresh->rider_id !== null) {
            $this->notifyCancellation($fresh, 'The ride was cancelled.', 'system');
        }

        return DispatchResult::ok(['ride' => RideView::forPassenger($fresh)], 200, $fresh);
    }

    /** Ops close a trip the rider never completed: same commission and ledger as the rider's complete. */
    public function completeBySystem(BodaRide $ride): DispatchResult
    {
        $changed = false;

        $fresh = DB::transaction(function () use ($ride, &$changed): BodaRide {
            $this->lock((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== RideStatus::InProgress) {
                return $fresh;
            }

            $this->markCompleted($fresh, now());
            $changed = true;

            return $fresh;
        });

        if (! $changed) {
            return DispatchResult::refused(409, 'Only a ride in progress can be completed. This one is '.str_replace('_', ' ', $fresh->status->value).'.', 'wrong_status', [
                'status' => $fresh->status->value,
            ], $fresh);
        }

        $this->presence->rideReleased((int) $fresh->rider_id, (int) $fresh->id);
        $this->changed((int) $fresh->id, RideStatus::Completed);
        $this->notify((int) $fresh->passenger_id, 'Ride complete', 'Your ride has been marked complete.', (int) $fresh->id);
        $this->notify(
            $this->riderUserId((int) $fresh->rider_id),
            'Ride closed by support',
            'Your ride was marked complete and its commission recorded.',
            (int) $fresh->id,
            push: new PushPayload(type: 'ride', data: ['referenceId' => (string) $fresh->id], audience: 'rider'),
            titleKey: 'notifications.boda.closed_by_support.title',
            messageKey: 'notifications.boda.closed_by_support.body',
        );

        return DispatchResult::ok(['ride' => RideView::forPassenger($fresh)], 200, $fresh);
    }

    /**
     * boda:sweep. Ids first, then guarded per-ride calls.
     *
     * @return array{advanced: int, no_rider: int, offline: int, not_ready: int, withdrawn: int, abandoned: int, stale_trips: int, missed_offers: int}
     */
    public function sweep(): array
    {
        BodaRideOffer::expireOverdue();
        $now = now();
        $out = ['advanced' => 0, 'no_rider' => 0, 'offline' => 0, 'not_ready' => 0, 'withdrawn' => 0, 'abandoned' => 0, 'stale_trips' => 0, 'missed_offers' => 0, 'commission_unpaid' => 0];

        // Repair deactivation crash gaps before choosing replacement riders.
        $out = array_merge($out, $this->presence->sweep($now));

        // Dispatch already skips them; this takes them off the map and tells them why.
        foreach ($this->order->streakedOnline() as $riderId) {
            try {
                $out['missed_offers'] += (int) $this->offlineForMissedOffers($riderId);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        // Online past midnight with that day unpaid: off the map, and told why. A ride under way finishes first.
        foreach ($this->owingOnline() as $riderId) {
            try {
                $out['commission_unpaid'] += (int) $this->offlineForOwing($riderId);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $out['withdrawn'] = count(app(OfferTransitions::class)->reconcileUnavailable());

        // Deletion commits before closeOut; recover only the waiting-ride gap.
        $deletedPassengers = BodaRide::where('status', RideStatus::Requested->value)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('users')
                ->whereColumn('users.id', 'boda_rides.passenger_id')
                ->where('users.status', true)->whereNull('users.deleted_at'))
            ->orderBy('id')->limit(500)->get();
        foreach ($deletedPassengers as $ride) {
            try {
                $this->cancelBySystem($ride, 'account_deleted', [RideStatus::Requested->value], requireInactivePassenger: true);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $stalled = BodaRide::where('status', RideStatus::Requested->value)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('boda_ride_offers as o')
                ->whereColumn('o.ride_id', 'boda_rides.id')
                ->where('o.status', OfferStatus::Pending->value)
                ->where('o.expires_at', '>=', $now))
            ->orderBy('id')
            ->pluck('id');

        foreach ($stalled as $id) {
            $ride = BodaRide::find($id);
            if ($ride === null) {
                continue;
            }
            try {
                $offer = $this->offerNext($ride);
                if ($offer !== null) {
                    $out['advanced']++;
                } elseif ($ride->refresh()->status === RideStatus::NoRider) {
                    $out['no_rider']++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $abandoned = BodaRide::whereIn('status', [RideStatus::Accepted->value, RideStatus::Arrived->value])
            ->whereRaw('COALESCE(arrived_at, accepted_at) < ?', [$now->copy()->subMinutes((int) config('boda.abandon_minutes', 60))])
            ->orderBy('id')
            ->pluck('id');

        foreach ($abandoned as $id) {
            $ride = BodaRide::find($id);
            if ($ride === null) {
                continue;
            }
            try {
                if ($this->cancelBySystem($ride, 'abandoned', [RideStatus::Accepted->value, RideStatus::Arrived->value])->ok) {
                    $out['abandoned']++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // A trip never completed would hold both parties' one-open-ride slot forever.
        // Cancelled, not completed: no commission is charged without a human.
        $stale = BodaRide::where('status', RideStatus::InProgress->value)
            ->whereRaw('COALESCE(started_at, accepted_at, requested_at) < ?', [$now->copy()->subHours((int) config('boda.stale_trip_hours', 12))])
            ->orderBy('id')
            ->pluck('id');

        foreach ($stale as $id) {
            $ride = BodaRide::find($id);
            if ($ride === null) {
                continue;
            }
            try {
                if ($this->cancelBySystem($ride, 'stale_trip', [RideStatus::InProgress->value])->ok) {
                    $out['stale_trips']++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** Re-checked under the rider's row lock, which accept and candidate selection also take. */
    private function offlineForMissedOffers(int $riderId): bool
    {
        $rider = DB::transaction(function () use ($riderId): ?BodaRider {
            $rider = BodaRider::whereKey($riderId)->lockForUpdate()->first();
            if ($rider === null || ! $this->order->streaked($riderId)
                || BodaRide::where('rider_id', $riderId)->whereIn('status', RideStatus::RIDER_OPEN)->exists()
                || BodaRideOffer::where('rider_id', $riderId)->where('status', OfferStatus::Pending->value)->exists()) {
                return null;
            }
            $this->presence->goOffline($rider, 'missed_offers');

            return $rider;
        });
        if ($rider === null) {
            return false;
        }

        $this->withdrawForRider($rider, 'rider_offline');
        $this->notifyOffline($rider, 'missed_offers');

        return true;
    }

    /**
     * Online riders owing an earlier day, on brands that collect the fee in the app.
     *
     * @return list<int>
     */
    private function owingOnline(): array
    {
        $brands = array_values(array_filter(array_map('strval', array_keys((array) config('boda.commission_payments.brands', []))),
            fn (string $b): bool => CommissionPayments::gateOn($b)));
        if ($brands === []) {
            return [];
        }

        return array_map('intval', DB::table('boda_rider_presence as p')
            ->join('boda_riders as r', 'r.id', '=', 'p.rider_id')
            ->where('p.online', true)
            ->whereIn('r.brand', $brands)
            ->whereRaw(RiderLedger::owingSql(), [CommissionPolicy::day(now())])
            ->orderBy('p.rider_id')
            ->limit(500)
            ->pluck('p.rider_id')
            ->all());
    }

    private function offlineForOwing(int $riderId): bool
    {
        $result = DB::transaction(function () use ($riderId): ?array {
            $rider = BodaRider::whereKey($riderId)->lockForUpdate()->first();
            if ($rider === null || ! CommissionPayments::gateOn((string) $rider->brand)
                || ! BodaRiderPresence::where('rider_id', $riderId)->where('online', true)->exists()
                || BodaRide::where('rider_id', $riderId)->whereIn('status', RideStatus::RIDER_OPEN)->exists()) {
                return null;
            }
            $owed = $this->ledger->owedBefore($riderId, CommissionPolicy::day(now()));
            if ($owed['cents'] <= 0) {
                return null;
            }
            $this->presence->goOffline($rider, 'commission_unpaid');

            return [$rider, $owed['cents']];
        });
        if ($result === null) {
            return false;
        }

        [$rider, $cents] = $result;
        $this->withdrawForRider($rider, 'rider_offline');
        $kes = CommissionPolicy::kes($cents);
        $this->notifyOffline($rider, 'commission_unpaid', ['amount' => number_format($kes, fmod($kes, 1.0) === 0.0 ? 0 : 2)]);

        return true;
    }

    /**
     * rider_offline: the rider was taken offline, and why. No ride to point at.
     *
     * @param  array<string, string|int>  $params
     */
    private function notifyOffline(BodaRider $rider, string $reason, array $params = []): void
    {
        $params = $reason === 'missed_offers' ? ['count' => (int) config('boda.dispatch.missed_offers', 3)] : $params;
        try {
            $user = User::find($rider->user_id);
            if ($user === null) {
                return;
            }
            // The stored copy is the push's English, so the two never drift.
            $this->notifications->dispatch(
                $user, NotificationType::Ride, __('notifications.boda.offline.title', [], 'en'),
                __('notifications.boda.offline.'.$reason, $params, 'en'),
                null, null, ['database', 'fcm'],
                titleKey: 'notifications.boda.offline.title',
                messageKey: 'notifications.boda.offline.'.$reason,
                params: $params,
                push: new PushPayload(
                    type: 'rider_offline',
                    data: ['reason' => $reason],
                    audience: 'rider',
                    collapseKey: 'rider_offline',
                    dedupeKey: 'rider_offline:'.$rider->id.':'.now()->getTimestamp(),
                ),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param  array<int, RideStatus>  $from */
    private function transition(BodaRide $ride, BodaRider $rider, RideStatus $to, array $from): DispatchResult
    {
        if ((int) $ride->rider_id !== (int) $rider->id) {
            return DispatchResult::refused(404, 'That ride was not found.', 'not_found');
        }

        $changed = false;

        $fresh = DB::transaction(function () use ($ride, $rider, $to, $from, &$changed): BodaRide {
            $this->lock((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if ((int) $fresh->rider_id !== (int) $rider->id || ! in_array($fresh->status, $from, true)) {
                return $fresh;
            }

            $now = now();
            if ($to === RideStatus::Completed) {
                $this->markCompleted($fresh, $now);
            } else {
                $values = ['status' => $to];
                if ($to === RideStatus::Arrived) {
                    $values['arrived_at'] = $now;
                } else {
                    $values['started_at'] = $now;
                    $values['arrived_at'] = $fresh->arrived_at ?? $now;
                }
                $fresh->forceFill($values)->save();
            }
            $changed = true;

            return $fresh;
        });

        if (! $changed) {
            if ((int) $fresh->rider_id !== (int) $rider->id) {
                return DispatchResult::refused(404, 'That ride was not found.', 'not_found');
            }
            if ($fresh->status === $to) {
                return DispatchResult::ok(['ride' => RideView::forRider($fresh)], 200, $fresh);   // a retry
            }

            return DispatchResult::refused(409, 'This ride is '.str_replace('_', ' ', $fresh->status->value).', so that step does not apply.', 'wrong_status', [
                'status' => $fresh->status->value,
            ], $fresh);
        }

        if ($to === RideStatus::Completed) {
            $this->presence->rideReleased((int) $rider->id, (int) $fresh->id);
        }
        $this->changed((int) $fresh->id, $to);
        if ($to === RideStatus::Arrived) {
            $this->notify((int) $fresh->passenger_id, 'Your rider has arrived: '.$rider->plate, 'Your rider is waiting at the pickup point.', (int) $fresh->id);
        } elseif ($to === RideStatus::Completed) {
            $this->notify((int) $fresh->passenger_id, 'Ride complete', 'You have arrived. Pay the rider KES '.number_format((float) $fresh->fare).'.', (int) $fresh->id);
        }

        return DispatchResult::ok(['ride' => RideView::forRider($fresh)], 200, $fresh);
    }

    /** Inside the ride's lock: completed, cash paid, charged under its frozen policy, ledgered once. */
    private function markCompleted(BodaRide $fresh, CarbonInterface $now): void
    {
        $riderId = (int) $fresh->rider_id;
        // Ride lock, then the rider's money lock: the day total read below is current.
        $this->ledger->lockRider($riderId);
        $day = CommissionPolicy::day($now);
        $charge = $this->commissions->charge($fresh, $riderId, $day);

        $fresh->forceFill([
            'status' => RideStatus::Completed,
            'completed_at' => $now,
            'commission' => CommissionPolicy::kes($charge['cents']),
            'paid_at' => $now,
        ])->save();

        $this->ledger->recordCashCommission($fresh, $day, $charge['capped']);
    }

    private function hasLiveOffer(int $rideId): bool
    {
        return BodaRideOffer::where('ride_id', $rideId)
            ->where('status', OfferStatus::Pending->value)
            ->where('expires_at', '>=', now())
            ->exists();
    }

    /** Forced removal, after any surrounding deactivation/accept transaction commits. */
    public function withdrawForRider(BodaRider $rider, string $reason): void
    {
        DB::afterCommit(function () use ($rider, $reason): void {
            try {
                foreach (app(OfferTransitions::class)->withdrawForRider($rider, $reason) as $rideId) {
                    $ride = BodaRide::find($rideId);
                    if ($ride !== null && $ride->status === RideStatus::Requested) {
                        $this->offerNext($ride);
                    }
                }
            } catch (\Throwable $error) {
                // The sweep repairs this gap; a committed action stays successful.
                try {
                    Log::warning('boda.offer_cleanup_failed', ['exception' => $error::class]);
                } catch (\Throwable) {
                }
            }
        });
    }

    private function withdrawPending(int $rideId, string $reason): void
    {
        app(OfferTransitions::class)->withdrawForRide($rideId, $reason);
    }

    /** Final database-only eligibility gate, after the existing location lookup. */
    private function candidateStillAvailable(int $riderId, BodaRide $ride): bool
    {
        $query = BodaRider::whereKey($riderId);
        $rider = DB::connection()->getDriverName() === 'pgsql'
            ? $query->lock('FOR UPDATE SKIP LOCKED')->first()
            : $query->lockForUpdate()->first();
        if ($rider === null) {
            return false;
        }
        $presence = BodaRiderPresence::where('rider_id', $riderId)->sharedLock()->first();

        return $rider->brand === $ride->brand && $rider->class === $ride->class
            && $rider->user_id !== $ride->passenger_id && $rider->readyToRide()
            && $presence !== null && $presence->brand === $ride->brand && $presence->online
            && User::whereKey($rider->user_id)->where('status', true)->exists()
            && ! BodaRide::where('rider_id', $riderId)->whereIn('status', RideStatus::RIDER_OPEN)->exists()
            && ! BodaRideOffer::where('rider_id', $riderId)->where('status', OfferStatus::Pending->value)->exists();
    }

    private function openRideIdFor(User $passenger): ?int
    {
        $id = BodaRide::where('passenger_id', $passenger->id)
            ->whereIn('status', RideStatus::OPEN)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function openRideExists(?int $rideId): DispatchResult
    {
        return DispatchResult::refused(409, 'You already have a ride in progress.', 'open_ride_exists', ['ride_id' => $rideId]);
    }

    private function riderUserId(int $riderId): ?int
    {
        $id = DB::table('boda_riders')->where('id', $riderId)->value('user_id');

        return $id !== null ? (int) $id : null;
    }

    /** Serialises everything that touches one ride. Transaction-scoped. */
    private function lock(int $rideId): void
    {
        OfferTransitions::lockRide($rideId);
    }

    private function searchMinutes(): int
    {
        return (int) config('boda.search_minutes', 3);
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    private function announceOffer(BodaRideOffer $offer): void
    {
        $offer->loadMissing('ride');
        $riderUserId = $this->riderUserId((int) $offer->rider_id);

        try {
            if ($riderUserId !== null) {
                BodaRideOffered::dispatch($riderUserId, (int) $offer->ride_id, RideView::offer($offer));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $ride = $offer->ride;
        $deadline = CarbonImmutable::instance($offer->expires_at);
        $this->notify(
            $riderUserId,
            'New ride request',
            'Pickup '.($ride?->pickup_address ?: 'nearby').' - KES '.number_format((float) ($ride?->fare ?? 0)).'.',
            (int) $offer->ride_id,
            ['fcm'],
            push: new PushPayload(
                type: 'ride_offer',
                data: [
                    'referenceId' => (string) $offer->ride_id,
                    'offerId' => (string) $offer->id,
                    'expiresAt' => $deadline->utc()->toIso8601String(),
                ],
                audience: 'rider',
                dataOnly: true,
                urgent: true,
                expiresAt: $deadline,
                condition: new DeliveryCondition('offer', (string) $offer->brand, (int) $offer->ride_id, (int) $offer->rider_id, (int) $offer->id, $deadline),
                collapseKey: 'boda_offer_'.$offer->id,
                notificationTag: 'boda_offer_'.$offer->id,
                dedupeKey: 'boda_offer_'.$offer->id,
            ),
            titleKey: 'notifications.boda.offer.'.($ride?->pickup_address ? 'title' : 'title_no_address'),
            messageKey: 'notifications.boda.offer.'.($ride?->dropoff_address ? 'body' : 'body_no_address'),
            params: [
                'fare' => number_format((float) ($ride?->fare ?? 0)),
                'pickup' => (string) $ride?->pickup_address,
                'dropoff' => (string) $ride?->dropoff_address,
                'pickup_distance' => number_format(max(0, (float) $offer->distance_km) * 1000),
                'distance' => number_format((float) ($ride?->distance_km ?? 0), 1),
            ],
        );

        try {
            AdvanceBodaDispatch::dispatch((int) $offer->ride_id)->delay($deadline->addSecond())->afterCommit();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyCancellation(BodaRide $ride, string $message, string $cause): void
    {
        $deadline = CarbonImmutable::instance($ride->cancelled_at ?? now())->addMinutes(5);
        $this->notify(
            $this->riderUserId((int) $ride->rider_id),
            'Ride cancelled',
            $message,
            (int) $ride->id,
            push: new PushPayload(
                type: 'ride_cancelled',
                data: ['referenceId' => (string) $ride->id],
                audience: 'rider',
                urgent: true,
                expiresAt: $deadline,
                condition: new DeliveryCondition('cancelled', (string) $ride->brand, (int) $ride->id, (int) $ride->rider_id, null, $deadline),
                collapseKey: 'boda_cancelled_'.$ride->id,
                notificationTag: 'boda_cancelled_'.$ride->id,
                dedupeKey: 'boda_cancelled_'.$ride->id,
            ),
            titleKey: 'notifications.boda.cancelled.title',
            messageKey: 'notifications.boda.cancelled.'.$cause,
        );
    }

    private function changed(int $rideId, RideStatus $status): void
    {
        try {
            BodaRideUpdated::dispatch($rideId, $status->value);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param  array<int, string>  $channels */
    private function notify(
        ?int $userId,
        string $title,
        string $message,
        int $rideId,
        array $channels = ['database', 'broadcast', 'fcm'],
        ?PushPayload $push = null,
        ?string $titleKey = null,
        ?string $messageKey = null,
        array $params = [],
    ): void {
        if ($userId === null) {
            return;
        }

        try {
            $user = User::find($userId);
            if ($user !== null) {
                $this->notifications->dispatch(
                    $user, NotificationType::Ride, $title, $message, (string) $rideId, null, $channels,
                    titleKey: $titleKey,
                    messageKey: $messageKey,
                    params: $params,
                    push: $push ?? new PushPayload(type: 'ride', data: ['referenceId' => (string) $rideId], audience: 'passenger'),
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
