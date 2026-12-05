<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Events\Boda\BodaOfferWithdrawn;
use App\Jobs\SendDevicePush;
use App\Models\Boda\BodaRideOffer;
use App\Models\FirebaseToken;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\PlatformNotification;
use App\Services\Boda\OfferWithdrawalPublisher;
use App\Services\Notifications\FcmSender;
use App\Services\Notifications\FirebaseCredentials;
use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Queues\QueueTestCase;

final class OfferWithdrawalPublisherTest extends QueueTestCase
{
    use BodaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
        config(['notifications.boda_push_v2' => true]);
    }

    private function withdrawal(): array
    {
        $rider = $this->makeRider(status: 'suspended');
        $ride = $this->rideAcceptedBy($this->makeRider());
        $offer = BodaRideOffer::create([
            'brand' => 'testing', 'ride_id' => $ride->id, 'rider_id' => $rider->id, 'status' => 'withdrawn',
            'distance_km' => 0.4, 'offered_at' => now()->subMinute(), 'expires_at' => now()->subSeconds(40), 'responded_at' => now(),
        ]);
        $args = [(int) $rider->user_id, 'testing', (int) $ride->id, (int) $rider->id, (int) $offer->id, 'assigned_elsewhere', CarbonImmutable::now()];

        return [$rider, $ride, $offer, $args];
    }

    #[Test]
    public function a_stale_withdrawal_is_not_broadcast_and_reverb_calls_are_bounded(): void
    {
        Event::fake([BodaOfferWithdrawn::class]);
        [, , , $args] = $this->withdrawal();
        $this->travel(5)->minutes();

        app(OfferWithdrawalPublisher::class)->broadcast(...$args);

        Event::assertNotDispatched(BodaOfferWithdrawn::class);
        $client = config('broadcasting.connections.reverb.client_options');
        $this->assertLessThanOrEqual(2, $client['connect_timeout']);
        $this->assertLessThanOrEqual(5, $client['timeout']);
    }

    #[Test]
    public function a_withdrawal_after_expiry_and_reassignment_has_only_owned_identifiers_and_a_new_bounded_deadline(): void
    {
        Event::fake([BodaOfferWithdrawn::class]);
        [$rider, $ride, $offer, $args] = $this->withdrawal();
        $publisher = app(OfferWithdrawalPublisher::class);
        $this->travel(30)->seconds();

        $publisher->broadcast(...$args);
        $publisher->push(...$args);

        $contract = json_decode(file_get_contents(base_path('tests/Fixtures/boda/offer_withdrawn_contract.json')), true, flags: JSON_THROW_ON_ERROR);
        Event::assertDispatched(BodaOfferWithdrawn::class, function ($event) use ($rider, $ride, $offer, $contract): bool {
            $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
            $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);
            $this->assertSame(['private-App.Models.User.'.$rider->user_id], array_map(fn ($channel) => $channel->name, $event->broadcastOn()));
            $this->assertSame($contract['event'], $event->broadcastAs());
            $this->assertSame($contract['broadcast_keys'], array_keys($event->broadcastWith()));
            $this->assertSame(['ride_id' => $ride->id, 'offer_id' => $offer->id, 'reason' => 'assigned_elsewhere'], $event->broadcastWith());

            return true;
        });
        $notification = Notification::sent($rider->user, PlatformNotification::class)->sole();
        $push = $notification->push;
        $this->assertSame(['fcm'], $notification->channels);
        $this->assertTrue($notification->afterCommit);
        $this->assertSame([FcmChannel::class => 'urgent'], $notification->viaConnections());
        $this->assertSame([FcmChannel::class => 'urgent'], $notification->viaQueues());
        $this->assertSame($contract['push_type'], $push->type);
        $this->assertSame(['referenceId' => (string) $ride->id, 'offerId' => (string) $offer->id], $push->data);
        $this->assertTrue($push->dataOnly && $push->urgent && $push->modernOnly);
        $this->assertSame('rider', $push->audience);
        $this->assertSame('offer:'.$offer->id.':withdrawn', $push->dedupeKey);
        $this->assertTrue($push->expiresAt->equalTo($args[6]->addMinutes(5)));
        $this->assertTrue($notification->retryUntil()->equalTo($push->expiresAt));
        $this->assertSame('withdrawn', $push->condition->kind);
        $this->assertSame([$args[1], $args[2], $args[3], $args[4]], [$push->condition->brand, $push->condition->rideId, $push->condition->riderId, $push->condition->offerId]);
        $this->assertTrue($notification->shouldSend($rider->user, FcmChannel::class));
        $this->assertSame(['title' => 'Ride offer withdrawn', 'message' => 'This ride offer is no longer available.'], $notification->fcmFor('en'));
        $this->assertSame(['title' => 'Ombi la safari limeondolewa', 'message' => 'Ombi hili la safari halipatikani tena.'], $notification->fcmFor('sw'));
        $this->assertSame($notification->fcmFor('en'), $notification->fcmFor(null));
        $publisher->push(...$args);
        $replayed = Notification::sent($rider->user, PlatformNotification::class)->last();
        $this->assertSame($notification->pushIdentity(), $replayed->pushIdentity());
        $this->assertTrue($replayed->retryUntil()->equalTo($notification->retryUntil()), 'Replay must not restart the delivery deadline.');
        Http::assertNothingSent();
    }

    #[Test]
    #[DataProvider('deviceBrands')]
    public function withdrawal_http_delivery_is_data_only_deduped_and_stays_with_its_brand(?string $brand, bool $changeDuringOAuth): void
    {
        [$rider, , , $args] = $this->withdrawal();
        $device = FirebaseToken::create(['user_id' => $rider->user_id, 'firebase_token' => 'withdrawal-install', 'brand' => $brand, 'locale' => 'sw']);
        $device->forceFill(['role' => 'rider'])->save();
        // The model stamps request Context on save; deliberately model legacy/other-brand installs afterwards.
        DB::table('firebase_tokens')->where('id', $device->id)->update(['brand' => $brand]);
        $device->refresh();
        $this->assertSame($brand, $device->brand);
        config(['notifications.legacy_device_role_fallback' => false]);
        $credentials = ['type' => 'service_account', 'project_id' => 'testing', 'private_key_id' => 'withdrawal-test', 'private_key' => 'never-used', 'client_email' => 'test@example.invalid'];
        config(['services.fcm.testing' => ['project_id' => 'testing', 'credentials_json' => base64_encode(json_encode($credentials))]]);
        Cache::put(FirebaseCredentials::cacheKey($credentials), 'fake-oauth', 600);
        Http::fake(['https://fcm.googleapis.com/v1/projects/testing/messages:send' => Http::response(['name' => 'accepted'])]);
        $sender = $changeDuringOAuth ? new class($device->id) extends FcmSender
        {
            public function __construct(private readonly int $deviceId) {}

            protected function typedAccessToken(array|string $credentials, int $timeout): ?string
            {
                DB::table('firebase_tokens')->where('id', $this->deviceId)->update(['brand' => 'other']);

                return 'fake-oauth';
            }
        } : app(FcmSender::class);
        app(OfferWithdrawalPublisher::class)->push(...$args);
        $notice = Notification::sent($rider->user, PlatformNotification::class)->sole();
        $this->travel(30)->seconds();
        foreach ([1, 2] as $attempt) {
            $job = (new SendDevicePush($rider->user_id, $device->id, $device->firebase_token, $notice))->withFakeQueueInteractions();
            $this->app->call([$job, 'handle'], ['sender' => $sender]);
        }

        if ($brand !== 'testing' || $changeDuringOAuth) {
            Http::assertNothingSent();
            $this->assertSame('skipped', DB::table('push_delivery_receipts')->sole()->outcome);

            return;
        }
        Http::assertSentCount(1);
        $contract = json_decode(file_get_contents(base_path('tests/Fixtures/boda/offer_withdrawn_contract.json')), true, flags: JSON_THROW_ON_ERROR);
        Http::assertSent(function ($request) use ($contract, $args): bool {
            $message = $request['message'];
            $this->assertArrayNotHasKey('notification', $message);
            $this->assertArrayNotHasKey('notification', $message['android']);
            $this->assertSame('HIGH', $message['android']['priority']);
            $this->assertSame('270s', $message['android']['ttl']);
            $this->assertSame($contract['push_type'], $message['data']['type']);
            $actual = array_keys($message['data']);
            $expected = $contract['push_data_keys'];
            sort($actual);
            sort($expected);
            $this->assertSame($expected, $actual);
            $this->assertSame((string) $args[2], $message['data']['referenceId']);
            $this->assertSame((string) $args[4], $message['data']['offerId']);
            $this->assertSame('Ombi la safari limeondolewa', $message['data']['title']);
            $this->assertSame('Ombi hili la safari halipatikani tena.', $message['data']['body']);

            return true;
        });
        $this->assertSame('accepted', DB::table('push_delivery_receipts')->sole()->outcome);
    }

    public static function deviceBrands(): array
    {
        return ['matching brand' => ['testing', false], 'known other brand' => ['other', false], 'unknown brand' => [null, false], 'brand changes during OAuth' => ['testing', true]];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function publication_rechecks_current_recipient_status_identity_and_every_brand(string $change): void
    {
        Event::fake([BodaOfferWithdrawn::class]);
        [$rider, $ride, $offer, $args] = $this->withdrawal();
        match ($change) {
            'pending', 'expired', 'accepted', 'declined' => $offer->forceFill(['status' => $change])->save(),
            'offer brand' => $offer->forceFill(['brand' => 'other'])->save(),
            'ride brand' => $ride->forceFill(['brand' => 'other'])->save(),
            'rider brand' => $rider->forceFill(['brand' => 'other'])->save(),
            'inactive user' => $rider->user->forceFill(['status' => false])->save(),
            'deleted user' => $rider->user->delete(),
            'changed owner' => $rider->forceFill(['user_id' => $this->makePassenger()->id])->save(),
            'foreign recipient' => $args[0] = $this->makePassenger()->id,
            'foreign ride' => $args[2] = $ride->id + 99999,
            'foreign rider' => $args[3] = $rider->id + 99999,
            'missing offer' => $args[4] = $offer->id + 99999,
            'free text reason' => $args[5] = 'A private supplied cancellation note',
        };

        app(OfferWithdrawalPublisher::class)->broadcast(...$args);
        app(OfferWithdrawalPublisher::class)->push(...$args);

        Event::assertNotDispatched(BodaOfferWithdrawn::class);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public static function refusals(): array
    {
        $cases = ['pending', 'expired', 'accepted', 'declined', 'offer brand', 'ride brand', 'rider brand', 'inactive user', 'deleted user', 'changed owner', 'foreign recipient', 'foreign ride', 'foreign rider', 'missing offer', 'free text reason'];

        return array_combine($cases, array_map(fn ($case) => [$case], $cases));
    }

    #[Test]
    #[DataProvider('pushSuppression')]
    public function format_rollback_and_elapsed_delivery_window_suppress_the_push(bool $modern, int $age): void
    {
        Event::fake([BodaOfferWithdrawn::class]);
        [, , , $args] = $this->withdrawal();
        config(['notifications.boda_push_v2' => $modern]);
        $this->travel($age)->seconds();

        app(OfferWithdrawalPublisher::class)->broadcast(...$args);
        app(OfferWithdrawalPublisher::class)->push(...$args);

        // Past the five-minute window neither channel publishes, so the row can finish.
        Event::assertDispatched(BodaOfferWithdrawn::class, $age < 300 ? 1 : 0);
        Notification::assertNothingSent();
    }

    public static function pushSuppression(): array
    {
        return ['old app format' => [false, 0], 'last second' => [true, 299], 'deadline passed' => [true, 301]];
    }

    #[Test]
    #[DataProvider('transactionOutcomes')]
    public function synchronous_broadcast_is_deferred_until_commit_and_discarded_on_rollback(bool $commit): void
    {
        [, , , $args] = $this->withdrawal();
        $published = [];
        $driver = Mockery::mock(Broadcaster::class);
        $driver->shouldReceive('broadcast')->andReturnUsing(function ($channels, $event, $payload) use (&$published): void {
            $published[] = [$channels, $event, $payload, DB::transactionLevel()];
        });
        app(BroadcastManager::class)->extend('withdrawal-test', fn () => $driver);
        config(['broadcasting.default' => 'withdrawal-test', 'broadcasting.connections.withdrawal-test' => ['driver' => 'withdrawal-test']]);
        Bus::fake()->except([BroadcastEvent::class]);
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            app(OfferWithdrawalPublisher::class)->broadcast(...$args);
            $this->assertSame([], $published);
            $commit ? DB::commit() : DB::rollBack();
            $this->assertCount($commit ? 1 : 0, $published);
            if ($commit) {
                $this->assertSame('boda.offer.withdrawn', $published[0][1]);
                $this->assertSame($level, $published[0][3], 'The application transaction must have ended before provider publication.');
                $this->assertSame('assigned_elsewhere', $published[0][2]['reason']);
            }
            Bus::assertNothingDispatched();
            Http::assertNothingSent();
        } finally {
            DB::rollBack($level);
        }
    }

    public static function transactionOutcomes(): array
    {
        return ['commit' => [true], 'rollback' => [false]];
    }

    #[Test]
    public function broadcast_provider_failure_reaches_the_durable_relay_for_retry(): void
    {
        [, , , $args] = $this->withdrawal();
        $driver = Mockery::mock(Broadcaster::class);
        $driver->shouldReceive('broadcast')->once()->andThrow(new RuntimeException('offline broadcaster failure'));
        app(BroadcastManager::class)->extend('withdrawal-test', fn () => $driver);
        config(['broadcasting.default' => 'withdrawal-test', 'broadcasting.connections.withdrawal-test' => ['driver' => 'withdrawal-test']]);
        Bus::fake()->except([BroadcastEvent::class]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('offline broadcaster failure');

        app(OfferWithdrawalPublisher::class)->broadcast(...$args);
    }
}
