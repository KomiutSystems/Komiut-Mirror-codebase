<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Enums\UserType;
use App\Events\Boda\BodaPassengerRideEvent;
use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Models\User;
use App\Services\Boda\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Boda test fixtures. Use from a Tests\Feature\Queues\QueueTestCase subclass
 * (needs makeUser/nextSequence). setUpBodaFixtures runs automatically: brand
 * Context 'testing', time frozen to a whole second, boda broadcasts faked.
 */
trait BodaFixtures
{
    /** Kencom, Nairobi CBD. */
    protected float $pickupLat = -1.2864;

    protected float $pickupLng = 36.8250;

    /** Westlands. */
    protected float $dropoffLat = -1.2676;

    protected float $dropoffLng = 36.8108;

    protected function setUpBodaFixtures(): void
    {
        Context::add('brand', 'testing');
        // Whole seconds: the timestamp columns have no fraction.
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        // Only these: a bare Event::fake() would also swallow the model hooks that stamp brand.
        Event::fake([BodaRideOffered::class, BodaRideUpdated::class, BodaRiderMoved::class, BodaPassengerRideEvent::class]);
    }

    protected function boda(): Dispatcher
    {
        return app(Dispatcher::class);
    }

    protected function makePassenger(): User
    {
        $user = $this->makeUser();
        $user->forceFill(['type' => UserType::Passenger, 'sacco_id' => null])->save();

        return $user;
    }

    /** @param  array<string, mixed>  $attrs */
    protected function makeRider(?User $user = null, string $status = 'approved', array $attrs = []): BodaRider
    {
        $user ??= $this->makePassenger();
        $n = $this->nextSequence();

        return BodaRider::create(array_merge([
            'user_id' => $user->id,
            'brand' => 'testing',
            'class' => 'boda',
            'plate' => BodaRider::normalisePlate('KMC '.str_pad((string) $n, 3, '0', STR_PAD_LEFT).'A'),
            'bike_make' => 'Honda',
            'bike_model' => 'Ace 125',
            'bike_color' => 'Red',
            'licence_number' => 'DL'.$n,
            'national_id' => (string) (30000000 + $n),
            'status' => $status,
            'approved_at' => $status === 'approved' ? now() : null,
            // Ready to ride once approved: documents verified, a year left on each.
            'licence_verified_at' => now(),
            'licence_expires_on' => now()->addYear()->toDateString(),
            'insurer' => 'Jubilee',
            'insurance_number' => 'INS'.$n,
            'insurance_verified_at' => now(),
            'insurance_expires_on' => now()->addYear()->toDateString(),
        ], $attrs));
    }

    /** Online with a fix $ageSeconds old at ($lat, $lng). */
    protected function onlineAt(BodaRider $rider, float $lat, float $lng, int $ageSeconds = 0, bool $online = true): BodaRiderPresence
    {
        DB::table('boda_rider_presence')->upsert([[
            'rider_id' => $rider->id,
            'brand' => $rider->brand,
            'online' => $online,
            'latitude' => $lat,
            'longitude' => $lng,
            'heading' => 0,
            'recorded_at' => now()->subSeconds($ageSeconds),
            'updated_at' => now(),
        ]], ['rider_id'], ['brand', 'online', 'latitude', 'longitude', 'heading', 'recorded_at', 'updated_at']);

        return BodaRiderPresence::findOrFail($rider->id);
    }

    /** Online $km north of the default pickup. */
    protected function onlineNearPickup(BodaRider $rider, float $km, int $ageSeconds = 0, bool $online = true): BodaRiderPresence
    {
        return $this->onlineAt($rider, $this->pickupLat + $km / 111.195, $this->pickupLng, $ageSeconds, $online);
    }

    /** An approved rider, online $km from the default pickup. */
    protected function riderNearPickup(float $km, ?User $user = null): BodaRider
    {
        $rider = $this->makeRider($user);
        $this->onlineNearPickup($rider, $km);

        return $rider;
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    protected function trip(array $over = []): array
    {
        return array_merge([
            'pickup_latitude' => $this->pickupLat,
            'pickup_longitude' => $this->pickupLng,
            'pickup_address' => 'Kencom, Moi Avenue',
            'dropoff_latitude' => $this->dropoffLat,
            'dropoff_longitude' => $this->dropoffLng,
            'dropoff_address' => 'Sarit Centre, Westlands',
            'payment_method' => 'cash',
        ], $over);
    }

    /** @param  array<string, mixed>  $over */
    protected function requestRide(User $passenger, array $over = []): BodaRide
    {
        $r = $this->boda()->request($passenger, $this->trip($over), null);
        $this->assertTrue($r->ok, 'request refused: '.json_encode($r->body));

        return $r->ride->refresh();
    }

    protected function pendingOffer(BodaRide $ride): ?BodaRideOffer
    {
        return BodaRideOffer::where('ride_id', $ride->id)->where('status', OfferStatus::Pending->value)->first();
    }

    /** A ride already accepted by $rider (fixture, no dispatch). */
    protected function rideAcceptedBy(BodaRider $rider, ?User $passenger = null, string $status = 'accepted'): BodaRide
    {
        $passenger ??= $this->makePassenger();

        return BodaRide::create([
            'brand' => 'testing',
            'class' => 'boda',
            'passenger_id' => $passenger->id,
            'rider_id' => $rider->id,
            'status' => $status,
            'pickup_latitude' => $this->pickupLat,
            'pickup_longitude' => $this->pickupLng,
            'dropoff_latitude' => $this->dropoffLat,
            'dropoff_longitude' => $this->dropoffLng,
            'distance_km' => 3.4,
            'duration_minutes' => 10,
            'fare' => 200,
            'payment_method' => 'cash',
            'requested_at' => now(),
            'dispatch_deadline' => now()->addMinutes(3),
            'accepted_at' => in_array($status, RideStatus::RIDER_OPEN, true) || $status === 'completed' ? now() : null,
        ]);
    }

    /** Request, then accept with whoever got the offer. */
    protected function acceptedRide(User $passenger): BodaRide
    {
        $ride = $this->requestRide($passenger);
        $offer = $this->pendingOffer($ride);
        $this->assertNotNull($offer, 'no rider was offered the ride');
        $r = $this->boda()->accept(BodaRider::findOrFail($offer->rider_id), $offer);
        $this->assertTrue($r->ok, 'accept refused: '.json_encode($r->body));

        return $ride->refresh();
    }
}
