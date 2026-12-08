<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRideReport;
use App\Models\User;
use App\Services\Boda\Pricing;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** The passenger boda API over HTTP (2026-12-03). */
final class PassengerApiTest extends QueueTestCase
{
    use BodaFixtures;

    private const API = '/api/v1/auth/boda';

    private function actAs(User $user): User
    {
        Sanctum::actingAs($user);

        return $user;
    }

    /** @return array<string, float> */
    private function points(array $over = []): array
    {
        return array_merge([
            'pickup_latitude' => $this->pickupLat,
            'pickup_longitude' => $this->pickupLng,
            'dropoff_latitude' => $this->dropoffLat,
            'dropoff_longitude' => $this->dropoffLng,
        ], $over);
    }

    // ---- quote ----

    #[Test]
    public function a_quote_prices_the_trip_and_counts_free_riders_nearby(): void
    {
        $this->riderNearPickup(0.5);
        $this->riderNearPickup(1.2);
        $this->riderNearPickup(9.0);                           // outside the 5 km radius
        $this->onlineNearPickup($this->makeRider(), 0.3, 60);  // stale fix
        $this->onlineNearPickup($this->makeRider(null, 'pending'), 0.3);
        $this->actAs($this->makePassenger());

        $res = $this->getJson(self::API.'/quote?'.http_build_query($this->points()));

        $expected = app(Pricing::class)->quote($this->pickupLat, $this->pickupLng, $this->dropoffLat, $this->dropoffLng, 'testing');
        $res->assertOk()->assertExactJson($expected + ['riders_nearby' => 2, 'class' => 'boda', 'route' => null]);
        $this->assertGreaterThan(0, $res->json('fare'));
    }

    #[Test]
    public function a_quote_does_not_count_the_callers_own_rider_profile(): void
    {
        $me = $this->makePassenger();
        $this->riderNearPickup(0.2, $me);
        $this->actAs($me);

        $this->getJson(self::API.'/quote?'.http_build_query($this->points()))
            ->assertOk()
            ->assertJsonPath('riders_nearby', 0);
    }

    #[Test]
    public function a_quote_with_bad_coordinates_is_a_400(): void
    {
        $this->actAs($this->makePassenger());

        $this->getJson(self::API.'/quote?'.http_build_query(['pickup_latitude' => $this->pickupLat]))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['pickup_longitude', 'dropoff_latitude', 'dropoff_longitude']]);

        $this->getJson(self::API.'/quote?'.http_build_query($this->points(['pickup_latitude' => 91, 'dropoff_longitude' => -181])))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['pickup_latitude', 'dropoff_longitude']]);
    }

    #[Test]
    public function a_quote_for_the_same_place_is_refused(): void
    {
        $this->actAs($this->makePassenger());

        $this->getJson(self::API.'/quote?'.http_build_query($this->points([
            'dropoff_latitude' => $this->pickupLat + 0.001,   // ~110 m
            'dropoff_longitude' => $this->pickupLng,
        ])))->assertStatus(422)->assertJsonPath('reason', 'same_place');
    }

    // ---- request ----

    #[Test]
    public function requesting_a_ride_creates_it_and_offers_it_to_the_nearest_rider(): void
    {
        $this->riderNearPickup(1.5);
        $near = $this->riderNearPickup(0.4);
        $passenger = $this->actAs($this->makePassenger());

        $res = $this->postJson(self::API.'/rides', $this->trip());

        $res->assertStatus(201)
            ->assertJsonPath('ride.status', 'requested')
            ->assertJsonPath('ride.class', 'boda')
            ->assertJsonPath('ride.payment_method', 'cash')
            ->assertJsonPath('ride.pickup.address', 'Kencom, Moi Avenue')
            ->assertJsonPath('ride.dropoff.address', 'Sarit Centre, Westlands')
            ->assertJsonPath('ride.can_cancel', true)
            ->assertJsonPath('ride.rider', null)
            ->assertJsonPath('ride.paid', false);

        $ride = BodaRide::findOrFail($res->json('ride.id'));
        $this->assertSame($passenger->id, $ride->passenger_id);
        $this->assertSame('testing', $ride->brand);
        $this->assertSame((float) $res->json('ride.fare'), $ride->fare);
        $this->assertSame($near->id, $this->pendingOffer($ride)?->rider_id);
    }

    #[Test]
    public function a_request_with_invalid_fields_is_a_400_and_creates_nothing(): void
    {
        $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());

        $this->postJson(self::API.'/rides', $this->trip(['payment_method' => 'wallet']))
            ->assertStatus(400)
            ->assertJsonPath('errors.payment_method.0', 'Boda fares are paid to the rider directly.');

        $this->postJson(self::API.'/rides', $this->trip(['pickup_latitude' => -90.5, 'pickup_longitude' => 180.5]))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['pickup_latitude', 'pickup_longitude']]);

        $this->postJson(self::API.'/rides', $this->trip(['dropoff_latitude' => 'north', 'class' => 'car', 'expected_fare' => -5]))
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['dropoff_latitude', 'class', 'expected_fare']]);

        $this->postJson(self::API.'/rides', [])->assertStatus(400);

        $this->assertSame(0, BodaRide::count());
    }

    #[Test]
    public function a_request_for_the_same_place_is_refused(): void
    {
        $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());

        $this->postJson(self::API.'/rides', $this->trip([
            'dropoff_latitude' => $this->pickupLat,
            'dropoff_longitude' => $this->pickupLng,
        ]))->assertStatus(422)->assertExactJson([
            'error' => 'Your pickup and drop-off are the same place.',
            'reason' => 'same_place',
        ]);

        $this->assertSame(0, BodaRide::count());
    }

    #[Test]
    public function a_request_with_no_rider_nearby_is_refused_and_creates_no_ride(): void
    {
        $this->riderNearPickup(9.0);
        $this->actAs($this->makePassenger());

        $this->postJson(self::API.'/rides', $this->trip())
            ->assertStatus(422)
            ->assertJsonPath('reason', 'no_riders_nearby')
            ->assertJsonStructure(['error']);

        $this->assertSame(0, BodaRide::count());
    }

    #[Test]
    public function a_stale_expected_fare_is_refused_with_the_current_price(): void
    {
        $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());

        $res = $this->postJson(self::API.'/rides', $this->trip(['expected_fare' => 1]));

        $res->assertStatus(409)->assertJsonPath('reason', 'fare_changed');
        $fare = $res->json('fare');
        $this->assertIsNumeric($fare);   // 190.0 goes out as 190: no JSON_PRESERVE_ZERO_FRACTION
        $this->assertSame($fare, $res->json('quote.fare'));
        $this->assertSame(0, BodaRide::count());

        // The quoted fare goes through; the client may send it as an integer.
        $this->postJson(self::API.'/rides', $this->trip(['expected_fare' => (int) $fare]))
            ->assertStatus(201)
            ->assertJsonPath('ride.fare', $fare);
    }

    #[Test]
    public function a_second_request_while_a_ride_is_open_is_refused_with_its_id(): void
    {
        $this->riderNearPickup(0.4);
        $this->riderNearPickup(0.8);
        $this->actAs($this->makePassenger());

        $first = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201);

        $this->postJson(self::API.'/rides', $this->trip())
            ->assertStatus(409)
            ->assertJsonPath('reason', 'open_ride_exists')
            ->assertJsonPath('ride_id', $first->json('ride.id'));

        $this->assertSame(1, BodaRide::count());
    }

    #[Test]
    public function the_open_ride_refusal_holds_when_no_other_rider_is_free(): void
    {
        $this->riderNearPickup(0.4);   // holds the first ride's offer
        $this->actAs($this->makePassenger());

        $first = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201);

        $this->postJson(self::API.'/rides', $this->trip())
            ->assertStatus(409)
            ->assertJsonPath('reason', 'open_ride_exists')
            ->assertJsonPath('ride_id', $first->json('ride.id'));
    }

    #[Test]
    public function a_retried_request_with_the_same_idempotency_key_returns_the_same_ride(): void
    {
        $this->riderNearPickup(0.4);
        $this->riderNearPickup(0.8);
        $this->actAs($this->makePassenger());
        $headers = ['Idempotency-Key' => 'boda-tap-1'];

        $first = $this->postJson(self::API.'/rides', $this->trip(), $headers)->assertStatus(201);
        $again = $this->postJson(self::API.'/rides', $this->trip(), $headers)->assertStatus(201);

        $again->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('ride.id'), $again->json('ride.id'));
        $this->assertSame(1, BodaRide::count());
        $this->assertSame(1, BodaRide::firstOrFail()->offers()->count());
    }

    #[Test]
    public function a_rider_can_ride_as_a_passenger_and_is_never_offered_his_own_trip(): void
    {
        $me = $this->makePassenger();
        $mine = $this->riderNearPickup(0.1, $me);
        $this->actAs($me);

        // He is the only rider: nobody else to take it.
        $this->postJson(self::API.'/rides', $this->trip())->assertStatus(422)->assertJsonPath('reason', 'no_riders_nearby');

        $other = $this->riderNearPickup(0.6);
        $res = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201);

        $offer = $this->pendingOffer(BodaRide::findOrFail($res->json('ride.id')));
        $this->assertSame($other->id, $offer?->rider_id);
        $this->assertNotSame($mine->id, $offer?->rider_id);
    }

    // ---- current ----

    #[Test]
    public function current_is_null_without_an_open_ride(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');

        $this->getJson(self::API.'/rides/current')->assertOk()->assertExactJson(['ride' => null]);
    }

    #[Test]
    public function current_shows_the_assigned_rider_while_the_ride_is_live(): void
    {
        $rider = $this->riderNearPickup(0.5);
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($rider, $passenger);

        $this->getJson(self::API.'/rides/current')
            ->assertOk()
            ->assertJsonPath('ride.id', $ride->id)
            ->assertJsonPath('ride.status', 'accepted')
            ->assertJsonPath('ride.rider.id', $rider->id)
            ->assertJsonPath('ride.rider.plate', $rider->plate)
            ->assertJsonPath('ride.rider.phone', $rider->user->phone)
            ->assertJsonPath('ride.rider.bike.make', 'Honda');

        $this->assertNotNull($this->getJson(self::API.'/rides/current')->json('ride.rider.latitude'));
        $this->assertNotNull($this->getJson(self::API.'/rides/current')->json('ride.rider.distance_to_pickup_km'));
    }

    #[Test]
    public function current_moves_an_expired_offer_on_to_the_next_rider(): void
    {
        $first = $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());
        $rideId = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201)->json('ride.id');
        $this->assertSame($first->id, $this->pendingOffer(BodaRide::findOrFail($rideId))?->rider_id);

        $this->travel(21)->seconds();
        $second = $this->riderNearPickup(0.8);
        $this->onlineNearPickup($first, 0.4);

        $this->getJson(self::API.'/rides/current')
            ->assertOk()
            ->assertJsonPath('ride.id', $rideId)
            ->assertJsonPath('ride.status', 'requested');

        $ride = BodaRide::findOrFail($rideId);
        $this->assertSame($second->id, $this->pendingOffer($ride)?->rider_id);
        $this->assertSame(OfferStatus::Expired, $ride->offers()->where('rider_id', $first->id)->firstOrFail()->status);
    }

    #[Test]
    public function current_reports_no_rider_once_when_the_search_runs_out(): void
    {
        $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());
        $rideId = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201)->json('ride.id');

        $this->travel(4)->minutes();

        $this->getJson(self::API.'/rides/current')
            ->assertOk()
            ->assertJsonPath('ride.id', $rideId)
            ->assertJsonPath('ride.status', 'no_rider')
            ->assertJsonPath('ride.cancelled_by', 'system')
            ->assertJsonPath('ride.can_cancel', false)
            ->assertJsonPath('ride.searching_until', null);

        $this->getJson(self::API.'/rides/current')->assertOk()->assertExactJson(['ride' => null]);
    }

    // ---- history ----

    #[Test]
    public function history_lists_only_my_rides_newest_first_twenty_a_page(): void
    {
        $passenger = $this->makePassenger();
        $rider = $this->makeRider();
        for ($i = 0; $i < 22; $i++) {
            $this->rideAcceptedBy($rider, $passenger, 'completed');
        }
        $this->rideAcceptedBy($this->makeRider(), $this->makePassenger(), 'completed');   // someone else's
        $this->actAs($passenger);

        $page1 = $this->getJson(self::API.'/rides')->assertOk();
        $page1->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('total', 22)
            ->assertJsonCount(20, 'rides')
            ->assertJsonPath('rides.0.rider.plate', $rider->plate)
            ->assertJsonPath('rides.0.rider.phone', null);   // no contact after the trip

        $ids = collect($page1->json('rides'))->pluck('id')->all();
        $this->assertSame($ids, collect($ids)->sortDesc()->values()->all());

        $this->getJson(self::API.'/rides?page=2')->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonCount(2, 'rides');

        $this->getJson(self::API.'/rides?page=0')->assertStatus(400);
    }

    // ---- show ----

    #[Test]
    public function show_returns_my_ride_and_hides_everyone_elses(): void
    {
        $passenger = $this->makePassenger();
        $mine = $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');
        $theirs = $this->rideAcceptedBy($this->makeRider(), $this->makePassenger(), 'completed');
        $this->actAs($passenger);

        $this->getJson(self::API.'/rides/'.$mine->id)->assertOk()
            ->assertJsonPath('ride.id', $mine->id)
            ->assertJsonPath('ride.status', 'completed');

        $this->getJson(self::API.'/rides/'.$theirs->id)->assertNotFound()
            ->assertExactJson(['error' => 'That ride was not found.', 'reason' => 'not_found']);
        $this->getJson(self::API.'/rides/999999')->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->getJson(self::API.'/rides/abc')->assertNotFound();
    }

    #[Test]
    public function show_heals_a_stalled_ride(): void
    {
        $first = $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());
        $rideId = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201)->json('ride.id');

        $this->travel(21)->seconds();
        $second = $this->riderNearPickup(0.9);

        $this->getJson(self::API.'/rides/'.$rideId)->assertOk()->assertJsonPath('ride.status', 'requested');

        $this->assertSame($second->id, $this->pendingOffer(BodaRide::findOrFail($rideId))?->rider_id);
        $this->assertNotSame($first->id, $second->id);
    }

    // ---- cancel ----

    #[Test]
    public function a_passenger_cancels_a_requested_ride_and_a_repeat_is_harmless(): void
    {
        $rider = $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());
        $rideId = $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201)->json('ride.id');

        $this->postJson(self::API.'/rides/'.$rideId.'/cancel', ['reason' => 'changed_my_mind'])
            ->assertOk()
            ->assertJsonPath('ride.status', 'cancelled')
            ->assertJsonPath('ride.cancelled_by', 'passenger')
            ->assertJsonPath('ride.cancellation_reason', 'changed_my_mind')
            ->assertJsonPath('ride.can_cancel', false);

        $ride = BodaRide::findOrFail($rideId);
        $this->assertSame(RideStatus::Cancelled, $ride->status);
        $this->assertSame(OfferStatus::Withdrawn, $ride->offers()->where('rider_id', $rider->id)->firstOrFail()->status);

        $this->postJson(self::API.'/rides/'.$rideId.'/cancel')->assertOk()->assertJsonPath('ride.status', 'cancelled');

        // A new request is allowed once the old one is closed.
        $this->postJson(self::API.'/rides', $this->trip())->assertStatus(201);
    }

    #[Test]
    public function a_passenger_cancels_an_accepted_ride(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger);

        $this->postJson(self::API.'/rides/'.$ride->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('ride.status', 'cancelled')
            ->assertJsonPath('ride.rider.phone', null);
    }

    #[Test]
    public function a_started_ride_cannot_be_cancelled(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'in_progress');

        $this->postJson(self::API.'/rides/'.$ride->id.'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ride_in_progress')
            ->assertJsonStructure(['error']);

        $this->assertSame(RideStatus::InProgress, $ride->refresh()->status);
    }

    #[Test]
    public function a_closed_ride_cannot_be_cancelled(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');

        $this->postJson(self::API.'/rides/'.$ride->id.'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ride_closed')
            ->assertJsonPath('status', 'completed');
    }

    #[Test]
    public function another_passengers_ride_cannot_be_cancelled(): void
    {
        $theirs = $this->rideAcceptedBy($this->makeRider(), $this->makePassenger());
        $this->actAs($this->makePassenger());

        $this->postJson(self::API.'/rides/'.$theirs->id.'/cancel')->assertNotFound()->assertJsonPath('reason', 'not_found');

        $this->assertSame(RideStatus::Accepted, $theirs->refresh()->status);
    }

    // ---- rate ----

    #[Test]
    public function a_passenger_rates_a_completed_ride_once(): void
    {
        $rider = $this->makeRider();
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($rider, $passenger, 'completed');

        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 4, 'comment' => 'Careful rider'])
            ->assertStatus(201)
            ->assertJsonPath('rating.ride_id', $ride->id)
            ->assertJsonPath('rating.rater', 'passenger')
            ->assertJsonPath('rating.stars', 4)
            ->assertJsonPath('rating.comment', 'Careful rider');

        $rider->refresh();
        $this->assertSame(1, (int) $rider->rating_count);
        $this->assertSame(4.0, $rider->rating_average);

        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 5])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'already_rated');

        $this->assertSame(1, BodaRating::where('ride_id', $ride->id)->count());
    }

    #[Test]
    public function an_unfinished_ride_cannot_be_rated(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'in_progress');

        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 5])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ride_not_completed');
    }

    #[Test]
    public function a_rating_needs_one_to_five_stars(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');

        foreach ([['stars' => 6], ['stars' => 0], ['stars' => 'five'], []] as $body) {
            $this->postJson(self::API.'/rides/'.$ride->id.'/rate', $body)
                ->assertStatus(400)
                ->assertJsonStructure(['errors' => ['stars']]);
        }

        $this->assertSame(0, BodaRating::count());
    }

    #[Test]
    public function another_passengers_ride_cannot_be_rated(): void
    {
        $theirs = $this->rideAcceptedBy($this->makeRider(), $this->makePassenger(), 'completed');
        $this->actAs($this->makePassenger());

        $this->postJson(self::API.'/rides/'.$theirs->id.'/rate', ['stars' => 1])
            ->assertNotFound()
            ->assertJsonPath('reason', 'not_found');

        $this->assertSame(0, BodaRating::count());
    }

    #[Test]
    public function tags_below_four_stars_are_stored_in_order_and_returned(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');

        $res = $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 3, 'tags' => ['late', 'no_helmet'], 'comment' => 'Slow'])
            ->assertStatus(201)
            ->assertJsonPath('rating.tags', ['no_helmet', 'late'])
            ->assertJsonPath('rating.comment', 'Slow');
        $this->assertSame(['ride_id', 'rater', 'stars', 'comment', 'created_at', 'tags'], array_keys($res->json('rating')));
        $this->assertSame(['no_helmet', 'late'], BodaRating::sole()->tags);

        $this->getJson(self::API.'/rides/'.$ride->id)->assertOk()
            ->assertJsonPath('ride.rating', ['stars' => 3, 'tags' => ['no_helmet', 'late'], 'comment' => 'Slow']);
    }

    #[Test]
    public function tags_with_four_or_five_stars_are_refused(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');

        foreach ([4, 5] as $stars) {
            $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => $stars, 'tags' => ['rude']])
                ->assertStatus(422)
                ->assertExactJson(['error' => 'Tags are only for ratings below 4 stars.', 'reason' => 'tags_not_allowed']);
        }
        $this->assertSame(0, BodaRating::count());

        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 5, 'tags' => []])
            ->assertStatus(201)->assertJsonPath('rating.tags', []);
        $this->assertNull(BodaRating::sole()->tags);
        $this->assertNull(BodaRating::query()->toBase()->value('tags'));
    }

    #[Test]
    public function unknown_repeated_or_too_many_tags_and_a_long_comment_are_a_400(): void
    {
        $passenger = $this->actAs($this->makePassenger());
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'completed');

        foreach ([
            ['stars' => 2, 'tags' => ['drunk']],
            ['stars' => 2, 'tags' => ['late', 'late']],
            ['stars' => 2, 'tags' => 'late'],
            ['stars' => 2, 'tags' => ['late', 'rude', 'no_helmet', 'overcharged', 'unsafe_riding', 'late']],
        ] as $body) {
            $this->postJson(self::API.'/rides/'.$ride->id.'/rate', $body)->assertStatus(400)->assertJsonStructure(['errors']);
        }
        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 2, 'comment' => str_repeat('x', 501)])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['comment']]);
        $this->assertSame(0, BodaRating::count());

        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 1, 'tags' => BodaRating::PASSENGER_TAGS, 'comment' => str_repeat('x', 500)])
            ->assertStatus(201)->assertJsonPath('rating.tags', BodaRating::PASSENGER_TAGS);
    }

    #[Test]
    public function the_riders_rating_response_has_no_tags(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, $this->makePassenger(), 'completed');
        $this->actAs($rider->user);

        $res = $this->postJson(self::API.'/rider/rides/'.$ride->id.'/rate', ['stars' => 2])->assertStatus(201);
        $this->assertSame(['ride_id', 'rater', 'stars', 'comment', 'created_at'], array_keys($res->json('rating')));
        $this->assertNull(BodaRating::sole()->tags);
    }

    // ---- history: rating and reports ----

    #[Test]
    public function a_completed_ride_in_history_keeps_the_rider_card_and_carries_my_rating_and_reports(): void
    {
        $passenger = $this->makePassenger();
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.3);
        $rated = $this->rideAcceptedBy($rider, $passenger, 'completed');
        $unrated = $this->rideAcceptedBy($rider, $passenger, 'completed');
        BodaRating::create(['brand' => 'testing', 'ride_id' => $rated->id, 'rater' => BodaRating::PASSENGER, 'stars' => 2, 'comment' => 'Late', 'tags' => ['late']]);
        BodaRating::create(['brand' => 'testing', 'ride_id' => $rated->id, 'rater' => BodaRating::RIDER, 'stars' => 5]);
        $report = BodaRideReport::create(['brand' => 'testing', 'ride_id' => $rated->id, 'reporter_id' => $passenger->id, 'reason' => 'lost_item', 'note' => 'Umbrella', 'status' => 'in_review']);
        $this->actAs($passenger);

        $rides = collect($this->getJson(self::API.'/rides')->assertOk()->json('rides'))->keyBy('id');

        $card = $rides[$rated->id]['rider'];
        $this->assertSame([$rider->id, $rider->plate, ['make' => 'Honda', 'model' => 'Ace 125', 'color' => 'Red']], [$card['id'], $card['plate'], $card['bike']]);
        $this->assertNotNull($card['name']);
        foreach (['phone', 'latitude', 'longitude', 'heading', 'recorded_at', 'distance_to_pickup_km', 'minutes_to_pickup'] as $gone) {
            $this->assertNull($card[$gone], $gone);
        }
        $this->assertSame(['stars' => 2, 'tags' => ['late'], 'comment' => 'Late'], $rides[$rated->id]['rating']);
        $this->assertSame([['id' => (int) $report->id, 'reason' => 'lost_item', 'status' => 'in_review']], $rides[$rated->id]['reports']);
        $this->assertNull($rides[$unrated->id]['rating']);
        $this->assertSame([], $rides[$unrated->id]['reports']);
    }

    #[Test]
    public function an_open_ride_carries_no_rating_or_reports_and_asks_nothing_for_them(): void
    {
        $passenger = $this->makePassenger();
        $this->rideAcceptedBy($this->riderNearPickup(0.3), $passenger, 'in_progress');
        $this->actAs($passenger);

        DB::enableQueryLog();
        $res = $this->getJson(self::API.'/rides/current')->assertOk()->assertJsonPath('ride.rating', null)->assertJsonPath('ride.reports', []);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('boda_ratings', $sql);
        $this->assertStringNotContainsString('boda_ride_reports', $sql);
        $this->assertArrayHasKey('rating', $res->json('ride'));
    }

    #[Test]
    public function history_pages_cost_the_same_queries_for_two_rides_or_twenty(): void
    {
        $count = function (int $n): int {
            $passenger = $this->makePassenger();
            $rider = $this->makeRider();
            for ($i = 0; $i < $n; $i++) {
                $ride = $this->rideAcceptedBy($rider, $passenger, 'completed');
                BodaRating::create(['brand' => 'testing', 'ride_id' => $ride->id, 'rater' => BodaRating::PASSENGER, 'stars' => 3, 'tags' => ['rude']]);
                BodaRideReport::create(['brand' => 'testing', 'ride_id' => $ride->id, 'reporter_id' => $passenger->id, 'reason' => 'other', 'status' => 'open']);
            }
            $this->actAs($passenger);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::API.'/rides')->assertOk()->assertJsonCount($n, 'rides');
            $q = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $q;
        };

        $this->assertSame($count(2), $count(20));
    }

    // ---- auth ----

    #[Test]
    public function every_passenger_endpoint_needs_a_signed_in_user(): void
    {
        $ride = $this->rideAcceptedBy($this->makeRider(), $this->makePassenger(), 'completed');

        $this->getJson(self::API.'/quote?'.http_build_query($this->points()))->assertUnauthorized();
        $this->getJson(self::API.'/rides/current')->assertUnauthorized();
        $this->getJson(self::API.'/rides')->assertUnauthorized();
        $this->getJson(self::API.'/rides/'.$ride->id)->assertUnauthorized();
        $this->postJson(self::API.'/rides', $this->trip())->assertUnauthorized();
        $this->postJson(self::API.'/rides/'.$ride->id.'/cancel')->assertUnauthorized();
        $this->postJson(self::API.'/rides/'.$ride->id.'/rate', ['stars' => 5])->assertUnauthorized();
        $this->postJson(self::API.'/rides/'.$ride->id.'/reports', ['reason' => 'other'])->assertUnauthorized();
        $this->postJson('/api/auth/boda/rides', $this->trip(), ['Idempotency-Key' => 'anon-1'])->assertUnauthorized();

        $this->assertSame(1, BodaRide::count());
    }

    #[Test]
    public function the_legacy_auth_prefix_serves_the_same_api(): void
    {
        $this->riderNearPickup(0.4);
        $this->actAs($this->makePassenger());

        $id = $this->postJson('/api/auth/boda/rides', $this->trip())->assertStatus(201)->json('ride.id');

        $this->getJson('/api/auth/boda/rides/'.$id)->assertOk()->assertJsonPath('ride.id', $id);
    }
}
