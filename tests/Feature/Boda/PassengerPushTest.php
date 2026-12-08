<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\NotificationType;
use App\Events\Boda\BodaPassengerRideEvent;
use App\Jobs\SendDevicePush;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\FirebaseToken;
use App\Models\User;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\PlatformNotification;
use App\Services\Boda\PassengerUpdates;
use App\Services\Notifications\FcmSender;
use App\Services\Notifications\FirebaseCredentials;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Typed passenger pushes and their passenger-channel broadcasts, one per ride transition. */
final class PassengerPushTest extends QueueTestCase
{
    use BodaFixtures;

    private const FCM_URL = 'https://fcm.googleapis.com/v1/projects/testing/messages:send';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
        config(['boda.presence_driver' => 'database']);
    }

    /**
     * Drives one transition for real; returns [passenger, rider, ride].
     *
     * @return array{0: User, 1: BodaRider, 2: BodaRide}
     */
    private function drive(string $case): array
    {
        $passenger = $this->makePassenger();
        $rider = $this->riderNearPickup(0.6);
        switch ($case) {
            case 'accepted':
                $ride = $this->acceptedRide($passenger);
                break;
            case 'arrived':
                $ride = $this->rideAcceptedBy($rider, $passenger);
                $this->assertTrue($this->boda()->arrived($ride, $rider)->ok);
                break;
            case 'started':
                $ride = $this->rideAcceptedBy($rider, $passenger, 'arrived');
                $this->assertTrue($this->boda()->start($ride, $rider)->ok);
                break;
            case 'completed':
                $ride = $this->rideAcceptedBy($rider, $passenger, 'in_progress');
                $this->assertTrue($this->boda()->complete($ride, $rider)->ok);
                break;
            case 'completed_support':
                $ride = $this->rideAcceptedBy($rider, $passenger, 'in_progress');
                $this->assertTrue($this->boda()->completeBySystem($ride)->ok);
                break;
            case 'handed_back':
                $ride = $this->rideAcceptedBy($rider, $passenger);
                $this->assertTrue($this->boda()->cancelByRider($ride, $rider)->ok);
                break;
            case 'no_rider':
                $ride = $this->requestRide($passenger);
                $offer = $this->pendingOffer($ride);
                $this->assertNotNull($offer);
                $this->travel(4)->minutes();
                $this->assertTrue($this->boda()->decline($rider, $offer)->ok);
                break;
            default:
                $this->fail('unknown case '.$case);
        }

        return [$passenger, $rider, $ride->refresh()];
    }

    /** @return Collection<int, PlatformNotification> */
    private function passengerTyped(User $user): Collection
    {
        return Notification::sent($user, PlatformNotification::class)
            ->filter(fn (PlatformNotification $n): bool => in_array($n->push?->type, PassengerUpdates::TYPES, true))
            ->values();
    }

    #[Test]
    #[DataProvider('transitions')]
    public function each_transition_pushes_the_passenger_once_and_broadcasts_the_passenger_shape(
        string $case, string $type, string $status, array $en, array $sw,
    ): void {
        Http::fake();
        [$passenger, $rider, $ride] = $this->drive($case);

        $notice = $this->passengerTyped($passenger)->filter(fn ($n) => $n->push->type === $type)->sole();
        $this->assertCount(1, $this->passengerTyped($passenger));
        $this->assertSame(NotificationType::Ride, $notice->type);
        $this->assertSame((string) $ride->id, $notice->referenceId);
        $this->assertSame('passenger', $notice->push->audience);
        $this->assertSame(['referenceId' => (string) $ride->id], $notice->push->data);
        $this->assertSame($type !== 'ride_completed', $notice->push->urgent);
        $this->assertNull($notice->push->condition);
        $this->assertSame('boda_ride_'.$ride->id, $notice->push->collapseKey);

        // The rider's user is never the recipient of a passenger push.
        $this->assertCount(0, $this->passengerTyped($rider->user));

        $fill = fn (string $s): string => strtr($s, [':plate' => $rider->plate, ':fare' => number_format((float) $ride->fare), ':name' => $rider->user->firstname]);
        $this->assertSame(array_map($fill, $en), $notice->fcmFor('en'));
        $this->assertSame(array_map($fill, $sw), $notice->fcmFor('sw'));
        // The stored in-app copy is the English one.
        $this->assertSame($fill($en['title']), $notice->title);
        $this->assertSame($fill($en['message']), $notice->message);

        Event::assertDispatchedTimes(BodaPassengerRideEvent::class, 1);
        Event::assertDispatched(BodaPassengerRideEvent::class, function (BodaPassengerRideEvent $e) use ($ride, $type, $status): bool {
            $this->assertSame($ride->id, $e->rideId);
            $this->assertSame($type, $e->type);
            $this->assertSame('private-boda.ride.'.$ride->id.'.passenger', $e->broadcastOn()[0]->name);
            $this->assertCount(1, $e->broadcastOn());
            $this->assertSame($type, $e->broadcastAs());
            $this->assertSame($ride->id, $e->broadcastWith()['ride']['id']);
            $this->assertSame($status, $e->broadcastWith()['ride']['status']);
            if ($type === 'rider_handed_back' || $type === 'ride_no_rider') {
                $this->assertNull($e->broadcastWith()['ride']['rider']);
            } else {
                $this->assertSame($ride->rider_id, $e->broadcastWith()['ride']['rider']['id']);
            }

            return true;
        });
        Http::assertNothingSent();
    }

    public static function transitions(): array
    {
        return [
            'accepted' => ['accepted', 'ride_accepted', 'accepted',
                ['title' => 'Rider on the way: :plate', 'message' => ':name on :plate is coming to pick you up.'],
                ['title' => 'Mwendesha yuko njiani: :plate', 'message' => ':name kwenye :plate anakuja kukuchukua.']],
            'arrived' => ['arrived', 'rider_arrived', 'arrived',
                ['title' => 'Your rider has arrived: :plate', 'message' => 'Your rider is waiting at the pickup point.'],
                ['title' => 'Mwendesha amefika: :plate', 'message' => 'Mwendesha wako anakusubiri mahali pa kuchukuliwa.']],
            'started' => ['started', 'ride_started', 'in_progress',
                ['title' => 'Your trip has started', 'message' => 'You are on your way. The fare is KES :fare.'],
                ['title' => 'Safari yako imeanza', 'message' => 'Uko njiani. Nauli ni KES :fare.']],
            'completed' => ['completed', 'ride_completed', 'completed',
                ['title' => 'Ride complete', 'message' => 'You have arrived. Pay the rider KES :fare.'],
                ['title' => 'Safari imekamilika', 'message' => 'Umefika. Mlipe mwendesha KES :fare.']],
            'completed by support' => ['completed_support', 'ride_completed', 'completed',
                ['title' => 'Ride complete', 'message' => 'Your ride has been marked complete.'],
                ['title' => 'Safari imekamilika', 'message' => 'Safari yako imewekwa kama imekamilika.']],
            'handed back' => ['handed_back', 'rider_handed_back', 'requested',
                ['title' => 'Finding you another rider (:plate cancelled)', 'message' => 'Your rider cancelled. We are finding you another one.'],
                ['title' => 'Tunakutafutia mwendesha mwingine (:plate ameghairi)', 'message' => 'Mwendesha wako ameghairi. Tunakutafutia mwingine.']],
            'no rider' => ['no_rider', 'ride_no_rider', 'no_rider',
                ['title' => 'No rider found', 'message' => 'We could not find a rider for your trip. Please try again.'],
                ['title' => 'Hakuna mwendesha aliyepatikana', 'message' => 'Hatukupata mwendesha kwa safari yako. Tafadhali jaribu tena.']],
        ];
    }

    #[Test]
    public function a_rider_with_no_first_name_gets_the_no_name_copy(): void
    {
        $rider = $this->riderNearPickup(0.6);
        DB::table('users')->where('id', $rider->user_id)->update(['firstname' => '']);
        $passenger = $this->makePassenger();
        $this->acceptedRide($passenger);

        $notice = $this->passengerTyped($passenger)->sole();
        $this->assertSame('Your rider on '.$rider->plate.' is coming to pick you up.', $notice->message);
        $this->assertSame('Your rider on '.$rider->plate.' is coming to pick you up.', $notice->fcmFor('en')['message']);
        $this->assertSame('Mwendesha wako kwenye '.$rider->plate.' anakuja kukuchukua.', $notice->fcmFor('sw')['message']);
    }

    #[Test]
    public function a_hand_back_then_another_riders_accept_is_a_second_accepted_push(): void
    {
        Http::fake();
        $this->riderNearPickup(0.4);
        $this->riderNearPickup(0.8);
        $passenger = $this->makePassenger();
        $ride = $this->acceptedRide($passenger);
        $first = BodaRider::findOrFail($ride->rider_id);

        $this->assertTrue($this->boda()->cancelByRider($ride, $first)->ok);
        $offer = $this->pendingOffer($ride->refresh());
        $this->assertNotNull($offer);
        $this->assertNotSame($first->id, $offer->rider_id);
        $second = BodaRider::findOrFail($offer->rider_id);
        $this->assertTrue($this->boda()->accept($second, $offer)->ok);

        $typed = $this->passengerTyped($passenger);
        $this->assertSame(['ride_accepted', 'rider_handed_back', 'ride_accepted'], $typed->map(fn ($n) => $n->push->type)->all());
        $accepts = $typed->filter(fn ($n) => $n->push->type === 'ride_accepted')->values();
        $this->assertNotSame($accepts[0]->push->dedupeKey, $accepts[1]->push->dedupeKey);
        $this->assertNotSame($accepts[0]->push->dedupeIdentity('x'), $accepts[1]->push->dedupeIdentity('x'));
        $this->assertSame('Rider on the way: '.$second->plate, $accepts[1]->title);
        Event::assertDispatched(BodaPassengerRideEvent::class, fn ($e) => $e->type === 'ride_accepted' && $e->ride['rider']['id'] === $second->id);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_repeated_transition_does_not_push_twice(): void
    {
        Http::fake();
        $rider = $this->riderNearPickup(0.6);
        $passenger = $this->makePassenger();
        $ride = $this->rideAcceptedBy($rider, $passenger);
        $this->assertTrue($this->boda()->arrived($ride, $rider)->ok);
        $this->assertTrue($this->boda()->arrived($ride, $rider)->ok);   // a retry: 200, no new push

        $this->assertCount(1, $this->passengerTyped($passenger));
        Event::assertDispatchedTimes(BodaPassengerRideEvent::class, 1);
    }

    private function device(int $userId, string $token, ?string $role, string $locale = 'en'): FirebaseToken
    {
        $device = FirebaseToken::create(['user_id' => $userId, 'firebase_token' => $token, 'locale' => $locale, 'brand' => 'testing']);
        $device->forceFill(['role' => $role])->save();

        return $device;
    }

    #[Test]
    #[DataProvider('legacyFallback')]
    public function passenger_pushes_fan_out_to_passenger_devices_only(bool $fallback): void
    {
        Http::fake();
        config(['notifications.legacy_device_role_fallback' => $fallback]);
        $rider = $this->riderNearPickup(0.6);
        $passenger = $this->makePassenger();
        $asPassenger = $this->device($passenger->id, 'passenger-phone', 'passenger');
        $asRider = $this->device($passenger->id, 'passenger-rider-app', 'rider');
        $unmarked = $this->device($passenger->id, 'passenger-old-app', null);
        $ridersPhone = $this->device($rider->user_id, 'rider-phone', 'rider');
        $ridersOldPhone = $this->device($rider->user_id, 'rider-old-app', null);

        $this->acceptedRide($passenger);
        $notification = $this->passengerTyped($passenger)->sole();
        app(FcmChannel::class)->send($passenger, $notification);

        $sent = Bus::dispatched(SendDevicePush::class)->map(fn (SendDevicePush $j): int => $j->deviceId)->sort()->values()->all();
        $expected = $fallback ? [$asPassenger->id, $unmarked->id] : [$asPassenger->id];
        $this->assertSame($expected, $sent);
        foreach ([$asRider, $ridersPhone, $ridersOldPhone] as $never) {
            Bus::assertNotDispatched(SendDevicePush::class, fn (SendDevicePush $j): bool => $j->deviceId === $never->id);
        }
        Bus::assertDispatched(SendDevicePush::class, fn (SendDevicePush $j): bool => $j->recipientUserId === $passenger->id
            && $j->connection === 'urgent' && $j->queue === 'urgent');
        Http::assertNothingSent();
    }

    public static function legacyFallback(): array
    {
        return ['role fallback off' => [false], 'role fallback on' => [true]];
    }

    #[Test]
    #[DataProvider('wireVersions')]
    public function the_legacy_wire_keeps_type_ride_and_the_typed_wire_names_the_event(bool $modern): void
    {
        config(['notifications.boda_push_v2' => $modern]);
        $key = ['type' => 'service_account', 'project_id' => 'testing', 'private_key_id' => 'typed-test', 'private_key' => 'never-used', 'client_email' => 'test@example.invalid'];
        config(['services.fcm.testing' => ['project_id' => 'testing', 'credentials_json' => base64_encode(json_encode($key))]]);
        Cache::put(FirebaseCredentials::cacheKey($key), 'fake-oauth', 600);

        $this->riderNearPickup(0.6);
        $passenger = $this->makePassenger();
        $device = $this->device($passenger->id, 'passenger-phone', 'passenger', 'sw');
        $ride = $this->acceptedRide($passenger);
        $notification = $this->passengerTyped($passenger)->sole();

        Http::fake([self::FCM_URL => Http::response(['name' => 'accepted'])]);
        $job = (new SendDevicePush((int) $device->user_id, (int) $device->id, (string) $device->firebase_token, $notification))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle'], ['sender' => app(FcmSender::class)]);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($modern, $ride): bool {
            $data = $request['message']['data'];
            if ($modern) {
                $this->assertSame('ride_accepted', $data['type']);
                $this->assertSame((string) $ride->id, $data['referenceId']);
            } else {
                $this->assertSame(['type' => 'ride', 'referenceId' => (string) $ride->id], $data);
            }

            return true;
        });
    }

    public static function wireVersions(): array
    {
        return ['legacy wire' => [false], 'typed wire' => [true]];
    }

    #[Test]
    public function the_whole_lifecycle_makes_no_http_call(): void
    {
        Http::fake();
        $rider = $this->riderNearPickup(0.6);
        $passenger = $this->makePassenger();
        $ride = $this->acceptedRide($passenger);
        $this->assertTrue($this->boda()->arrived($ride, $rider)->ok);
        $this->assertTrue($this->boda()->start($ride, $rider)->ok);
        $this->assertTrue($this->boda()->complete($ride, $rider)->ok);

        $this->assertSame(['ride_accepted', 'rider_arrived', 'ride_started', 'ride_completed'], $this->passengerTyped($passenger)->map(fn ($n) => $n->push->type)->all());
        Http::assertNothingSent();
    }
}
