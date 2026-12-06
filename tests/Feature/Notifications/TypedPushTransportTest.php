<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\NotificationType;
use App\Http\Resources\NotificationResource;
use App\Jobs\SendDevicePush;
use App\Models\FirebaseToken;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\PlatformNotification;
use App\Services\Boda\OfferWithdrawalPublisher;
use App\Services\Notifications\DeliveryCondition;
use App\Services\Notifications\FcmSender;
use App\Services\Notifications\FirebaseCredentials;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\PushPayload;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class TypedPushTransportTest extends QueueTestCase
{
    use BodaFixtures;

    private const URL = 'https://fcm.googleapis.com/v1/projects/testing/messages:send';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['notifications.boda_push_v2' => true, 'notifications.legacy_device_role_fallback' => true]);
        $key = ['type' => 'service_account', 'project_id' => 'testing', 'private_key_id' => 'typed-test', 'private_key' => 'never-used', 'client_email' => 'test@example.invalid'];
        config(['services.fcm.testing' => ['project_id' => 'testing', 'credentials_json' => base64_encode(json_encode($key))]]);
        Cache::put(FirebaseCredentials::cacheKey($key), 'fake-oauth', 600);
        Lang::addLines(['test.push.title' => 'Ride offer', 'test.push.body' => 'Collect the passenger'], 'en');
        Lang::addLines(['test.push.title' => 'Ombi la safari', 'test.push.body' => 'Mchukue abiria'], 'sw');
    }

    private function notification(?PushPayload $push = null, array $channels = ['fcm']): PlatformNotification
    {
        return new PlatformNotification(
            NotificationType::Ride, 'Ride offer', 'Collect the passenger', '42', channels: $channels,
            titleKey: 'test.push.title', messageKey: 'test.push.body',
            push: $push ?? new PushPayload('ride_offer', ['offerId' => '7', 'expiresAt' => CarbonImmutable::now()->addMinutes(5)->toIso8601String()], 'rider', true, true, CarbonImmutable::now()->addMinutes(5), dedupeKey: 'offer7'),
        );
    }

    private function device(int $userId, string $token, ?string $role = 'rider', string $locale = 'en'): FirebaseToken
    {
        $device = FirebaseToken::create(['user_id' => $userId, 'firebase_token' => $token, 'locale' => $locale, 'brand' => 'testing']);
        $device->forceFill(['role' => $role])->save();

        return $device;
    }

    private function deliver(FirebaseToken $device, PlatformNotification $notification, ?FcmSender $sender = null): SendDevicePush
    {
        $job = (new SendDevicePush((int) $device->user_id, (int) $device->id, (string) $device->firebase_token, $notification))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle'], ['sender' => $sender ?? app(FcmSender::class)]);

        return $job;
    }

    private function duringOAuth(Closure $action): FcmSender
    {
        return new class($action) extends FcmSender
        {
            public function __construct(private readonly Closure $action) {}

            protected function typedAccessToken(array|string $credentials, int $timeout): ?string
            {
                ($this->action)();

                return 'fake-oauth';
            }
        };
    }

    #[Test]
    #[DataProvider('wireVersions')]
    public function the_format_gate_preserves_legacy_shape_while_both_modes_have_urgency_and_ttl(bool $modern): void
    {
        config(['notifications.boda_push_v2' => $modern]);
        $user = $this->makeUser();
        $device = $this->device($user->id, 'device', locale: 'sw');
        Http::fake([self::URL => Http::response(['name' => 'accepted'])]);

        $this->deliver($device, $this->notification());

        Http::assertSent(function ($request) use ($modern): bool {
            $message = $request['message'];
            $this->assertSame('HIGH', $message['android']['priority']);
            $this->assertGreaterThan(0, (int) $message['android']['ttl']);
            $this->assertLessThanOrEqual(300, (int) $message['android']['ttl']);
            if ($modern) {
                $this->assertArrayNotHasKey('notification', $message);
                $this->assertArrayNotHasKey('notification', $message['android']);
                $this->assertSame('ride_offer', $message['data']['type']);
                $this->assertSame('7', $message['data']['offerId']);
                $this->assertSame('Ombi la safari', $message['data']['title']);
                $this->assertSame('Mchukue abiria', $message['data']['body']);
            } else {
                $this->assertSame(['type' => 'ride', 'referenceId' => '42'], $message['data']);
                $this->assertSame(['title' => 'Ombi la safari', 'body' => 'Mchukue abiria'], $message['notification']);
            }

            return true;
        });
        $this->assertSame('accepted', DB::table('push_delivery_receipts')->sole()->outcome);
    }

    public static function wireVersions(): array
    {
        return ['legacy wire' => [false], 'typed wire' => [true]];
    }

    #[Test]
    #[DataProvider('modernOnlyFlagChanges')]
    public function a_queued_modern_only_withdrawal_never_becomes_a_visible_legacy_alert(string $when): void
    {
        $user = $this->makeUser();
        $device = $this->device($user->id, 'withdrawn');
        $push = new PushPayload('ride_offer_withdrawn', ['offerId' => '7'], 'rider', true, true,
            CarbonImmutable::now()->addMinutes(5), dedupeKey: 'offer:7:withdrawn', modernOnly: true);
        $notification = $this->notification($push);
        $this->assertTrue($notification->shouldSend($user, FcmChannel::class));
        $sender = null;
        if ($when === 'before fanout') {
            config(['notifications.boda_push_v2' => false]);
            $this->assertFalse($notification->shouldSend($user, FcmChannel::class));
            (new FcmChannel(app(FcmSender::class)))->send($user, $notification);
            Bus::assertNotDispatched(SendDevicePush::class);
        } else {
            $sender = $this->duringOAuth(fn () => config(['notifications.boda_push_v2' => false]));
        }
        Http::fake([self::URL => Http::response(['name' => 'must-not-send'])]);

        $this->deliver($device, $notification, $sender);

        Http::assertNothingSent();
        $this->assertSame('skipped', DB::table('push_delivery_receipts')->sole()->outcome);
    }

    public static function modernOnlyFlagChanges(): array
    {
        return ['rollback before fanout/child' => ['before fanout'], 'rollback during OAuth' => ['during OAuth']];
    }

    #[Test]
    public function a_pre_deploy_typed_payload_without_modern_only_still_delivers_the_legacy_format(): void
    {
        $user = $this->makeUser();
        $device = $this->device($user->id, 'old-typed-job');
        $push = $this->notification()->push;
        $properties = get_object_vars($push);
        unset($properties['modernOnly']);
        $serialized = 'O:'.strlen(PushPayload::class).':"'.PushPayload::class.'":'.count($properties).':{';
        foreach ($properties as $key => $value) {
            $serialized .= serialize($key).serialize($value);
        }
        $old = unserialize($serialized.'}');
        $this->assertInstanceOf(PushPayload::class, $old);
        $this->assertFalse(isset($old->modernOnly));
        config(['notifications.boda_push_v2' => false]);
        $notification = $this->notification($old);
        $this->assertTrue($notification->shouldSend($user, FcmChannel::class));
        Http::fake([self::URL => Http::response(['name' => 'accepted'])]);

        $this->deliver($device, $notification);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['message']['data'] === ['type' => 'ride', 'referenceId' => '42']
            && isset($request['message']['notification']));
    }

    #[Test]
    public function fanout_filters_known_roles_and_preserves_configured_unknown_role_fallback(): void
    {
        config(['notifications.boda_push_v2' => false]);
        $user = $this->makeUser();
        $this->device($user->id, 'rider');
        $this->device($user->id, 'passenger', 'passenger');
        $this->device($user->id, 'legacy', null);
        (new FcmChannel(app(FcmSender::class)))->send($user, $this->notification());
        Bus::assertDispatched(SendDevicePush::class, 2);
        Bus::assertNotDispatched(SendDevicePush::class, fn ($job) => $job->deviceToken === 'passenger');
        Bus::assertDispatched(SendDevicePush::class, fn ($job) => $job->connection === 'urgent' && $job->queue === 'urgent' && $job->afterCommit);

        Bus::fake();
        config(['notifications.legacy_device_role_fallback' => false]);
        (new FcmChannel(app(FcmSender::class)))->send($user, $this->notification());
        Bus::assertDispatched(SendDevicePush::class, 1);
    }

    #[Test]
    #[DataProvider('preflightChanges')]
    public function post_oauth_preflight_stops_stale_ownership_roles_expiry_and_receipt_claims(string $change): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $device = $this->device($user->id, 'rider');
        $notification = $this->notification();
        $sender = $this->duringOAuth(function () use ($change, $device, $other, $notification): void {
            match ($change) {
                'owner' => DB::table('firebase_tokens')->where('id', $device->id)->update(['user_id' => $other->id]),
                'role' => DB::table('firebase_tokens')->where('id', $device->id)->update(['role' => 'passenger']),
                'logout' => DB::table('firebase_tokens')->where('id', $device->id)->delete(),
                'expired' => $this->travelTo($notification->push->expiresAt->addSecond()),
                'claim' => DB::table('push_delivery_receipts')->update(['claimed_until' => now()->subSecond()]),
                'brand' => DB::table('firebase_tokens')->where('id', $device->id)->update(['brand' => 'other']),
            };
        });

        $job = $this->deliver($device, $notification, $sender);

        Http::assertNothingSent();
        $this->assertNull(DB::table('push_delivery_receipts')->sole()->accepted_at);
        if ($change === 'brand') {
            $job->assertReleased(1);
        }
    }

    public static function preflightChanges(): array
    {
        return array_map(static fn ($change) => [$change], ['owner', 'role', 'logout', 'expired', 'claim', 'brand']);
    }

    #[Test]
    public function unregistered_response_cannot_delete_a_device_reassigned_while_http_was_in_flight(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $device = $this->device($user->id, 'handoff');
        Http::fake([self::URL => function () use ($device, $other) {
            DB::table('firebase_tokens')->where('id', $device->id)->update(['user_id' => $other->id, 'role' => 'passenger']);

            return Http::response(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        }]);

        $this->deliver($device, $this->notification());

        $this->assertSame($other->id, (int) $device->fresh()->user_id);
        $this->assertSame('permanent', DB::table('push_delivery_receipts')->sole()->outcome);
    }

    #[Test]
    public function an_unregistered_response_removes_only_the_unchanged_owned_install(): void
    {
        $user = $this->makeUser();
        $device = $this->device($user->id, 'dead');
        $other = $this->device($user->id, 'alive');
        Http::fake([self::URL => Http::response(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404)]);

        $this->deliver($device, $this->notification());

        $this->assertNull($device->fresh());
        $this->assertNotNull($other->fresh());
    }

    #[Test]
    public function retrying_one_failed_device_never_resends_an_accepted_sibling(): void
    {
        $user = $this->makeUser();
        $first = $this->device($user->id, 'one');
        $second = $this->device($user->id, 'two');
        $notification = $this->notification();
        Http::fake([self::URL => Http::sequence()->push(['name' => 'accepted'])->push([], 503)->push(['name' => 'accepted'])]);

        $this->deliver($first, $notification);
        $this->deliver($second, $notification)->assertReleased(1);
        $this->deliver($first, $notification);
        $this->deliver($second, $notification);

        Http::assertSentCount(3);
        $this->assertSame(2, DB::table('push_delivery_receipts')->whereNotNull('accepted_at')->count());
        $this->assertSame([1, 2], DB::table('push_delivery_receipts')->orderBy('id')->pluck('attempts')->all());
    }

    #[Test]
    #[DataProvider('providerRefusals')]
    public function only_transient_provider_errors_retry_and_the_retry_cannot_cross_the_deadline(int $status, array $headers, string $outcome, ?int $delay): void
    {
        $device = $this->device($this->makeUser()->id, 'rider');
        Http::fake([self::URL => Http::response([], $status, $headers)]);
        $push = new PushPayload('ride_offer', audience: 'rider', dataOnly: true, urgent: true, expiresAt: CarbonImmutable::now()->addSeconds(20), dedupeKey: 'offer');

        $job = $this->deliver($device, $this->notification($push));

        if ($delay !== null) {
            $job->assertReleased($delay);
        } else {
            $job->assertNotReleased();
        }
        $this->assertSame($outcome === 'retryable' ? null : $outcome, DB::table('push_delivery_receipts')->sole()->outcome);
        $this->assertNotNull($device->fresh());
    }

    public static function providerRefusals(): array
    {
        return [
            'bad payload' => [400, [], 'permanent', null],
            'bad credentials' => [401, [], 'permanent', null],
            'wrong project' => [403, [], 'permanent', null],
            'project404 is not automatically a dead device' => [404, [], 'permanent', null],
            'quota minimum60 exceeds offer lifetime' => [429, [], 'retry_exhausted', null],
            'unavailable honors retry after' => [503, ['Retry-After' => '3'], 'retryable', 3],
            'server retry delay exceeds lifetime' => [503, ['Retry-After' => '90'], 'retry_exhausted', null],
            'server error' => [500, [], 'retryable', 1],
        ];
    }

    #[Test]
    public function internal_document_dedupe_stays_out_of_rest_and_broadcast_and_cannot_merge_documents(): void
    {
        $user = $this->makeUser();
        $licence = new PushPayload('document_expiring', ['document' => 'licence'], 'rider', dedupeKey: 'same');
        $insurance = new PushPayload('document_expiring', ['document' => 'insurance'], 'rider', dedupeKey: 'same');
        $notification = $this->notification($licence, ['database', 'broadcast', 'fcm']);
        $notification->id = '00000000-0000-0000-0000-000000000001';
        $row = $user->notifications()->create(['id' => $notification->id, 'type' => PlatformNotification::class, 'data' => $notification->toDatabase($user)]);
        $this->assertArrayHasKey('_pushDedupeKey', $row->data);
        $this->assertArrayNotHasKey('_pushDedupeKey', NotificationResource::make($row)->resolve());
        $this->assertArrayNotHasKey('_pushDedupeKey', $notification->broadcastWith());
        $this->assertCount(5, $notification->toArray($user));
        Notification::fake();

        app(NotificationService::class)->dispatch($user, NotificationType::Ride, 'Ride offer', 'Collect the passenger', '42', push: $licence);
        Notification::assertNothingSent();
        app(NotificationService::class)->dispatch($user, NotificationType::Ride, 'Ride offer', 'Collect the passenger', '42', push: $insurance);
        Notification::assertSentTo($user, PlatformNotification::class, 1);
    }

    #[Test]
    public function a_queued_notification_from_before_the_new_properties_still_has_the_legacy_contract(): void
    {
        $legacy = new PlatformNotification(NotificationType::Ride, 'Old title', 'Old message', '42');
        $properties = get_object_vars($legacy);
        unset($properties['push'], $properties['pushCreatedAt']);
        $serialized = 'O:'.strlen(PlatformNotification::class).':"'.PlatformNotification::class.'":'.count($properties).':{';
        foreach ($properties as $key => $value) {
            $serialized .= serialize($key).serialize($value);
        }
        $restored = unserialize($serialized.'}');
        $this->assertNull($restored->push);
        $this->assertNull($restored->retryUntil());
        $this->assertSame([], $restored->viaQueues());
        $this->assertCount(5, $restored->toDatabase($this->makeUser()));
        $this->assertSame('ride', $restored->broadcastWith()['type']);
    }

    #[Test]
    public function only_fcm_only_notification_wrappers_expire_so_mixed_channel_history_is_retained(): void
    {
        $offer = $this->notification();
        $mixed = $this->notification(channels: ['database', 'broadcast', 'fcm']);
        $user = $this->makeUser();
        $wrapper = new SendQueuedNotifications($user, $offer, [FcmChannel::class]);
        $this->assertTrue($wrapper->retryUntil()->equalTo($offer->push->expiresAt));
        $this->assertNull((new SendQueuedNotifications($user, $mixed, ['database']))->retryUntil());
        $this->travelTo($offer->push->expiresAt->addSecond());
        $this->assertFalse($offer->shouldSend($user, FcmChannel::class));
        $this->assertFalse($mixed->shouldSend($user, FcmChannel::class));
        $this->assertTrue($mixed->shouldSend($user, 'database'));
        $this->assertTrue($mixed->shouldSend($user, 'broadcast'));
    }

    #[Test]
    #[DataProvider('currentOfferLifetimes')]
    public function post_oauth_offer_recheck_updates_both_ttl_and_the_app_countdown_without_extending_the_snapshot(int $currentSeconds): void
    {
        Notification::fake();
        config(['boda.presence_driver' => 'database']);
        $rider = $this->riderNearPickup(0.6);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $snapshot = CarbonImmutable::instance($offer->expires_at);
        $condition = new DeliveryCondition('offer', 'testing', $ride->id, $rider->id, $offer->id, $snapshot);
        $push = new PushPayload('ride_offer', ['offerId' => (string) $offer->id, 'expiresAt' => $snapshot->toIso8601String()], 'rider', true, true, $snapshot, $condition, dedupeKey: 'live-offer');
        $device = $this->device($rider->user_id, 'live-device');
        $changed = CarbonImmutable::now()->addSeconds($currentSeconds)->startOfSecond();
        $sender = $this->duringOAuth(fn () => DB::table('boda_ride_offers')->where('id', $offer->id)->update(['expires_at' => $changed]));
        Http::fake([self::URL => Http::response(['name' => 'accepted'])]);

        $this->deliver($device, $this->notification($push), $sender);

        $effective = $changed->lt($snapshot) ? $changed : $snapshot;
        Http::assertSent(function ($request) use ($effective, $currentSeconds): bool {
            $this->assertSame($effective->utc()->toIso8601String(), $request['message']['data']['expiresAt']);
            $this->assertGreaterThan(0, (int) $request['message']['android']['ttl']);
            $this->assertLessThanOrEqual(min(20, $currentSeconds), (int) $request['message']['android']['ttl']);

            return true;
        });
    }

    public static function currentOfferLifetimes(): array
    {
        return ['shortened during OAuth' => [7], 'extended on server cannot extend queued snapshot' => [60]];
    }

    #[Test]
    #[DataProvider('passengerRemovalColumns')]
    public function passenger_removal_during_oauth_suppresses_the_offer_but_its_withdrawal_still_reaches_the_rider(string $column): void
    {
        Notification::fake();
        config(['boda.presence_driver' => 'database']);
        $rider = $this->riderNearPickup(0.6);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $deadline = CarbonImmutable::instance($offer->expires_at);
        $notice = $this->notification(new PushPayload('ride_offer', ['offerId' => (string) $offer->id], 'rider', true, true, $deadline,
            new DeliveryCondition('offer', 'testing', $ride->id, $rider->id, $offer->id, $deadline), dedupeKey: 'offer:'.$offer->id));
        $device = $this->device($rider->user_id, 'passenger-removal');
        $sender = $this->duringOAuth(fn () => DB::table('users')->where('id', $ride->passenger_id)
            ->update([$column => $column === 'status' ? false : now()]));
        Http::fake([self::URL => Http::response(['name' => 'accepted'])]);

        $this->deliver($device, $notice, $sender);

        Http::assertNothingSent();
        $this->assertSame('skipped', DB::table('push_delivery_receipts')->sole()->outcome);
        $offer->forceFill(['status' => 'withdrawn', 'responded_at' => now()])->save();
        app(OfferWithdrawalPublisher::class)->push($rider->user_id, 'testing', $ride->id, $rider->id, $offer->id, 'account_deleted', CarbonImmutable::now());
        $withdrawal = Notification::sent($rider->user, PlatformNotification::class)
            ->first(fn ($notification) => $notification->push?->type === 'ride_offer_withdrawn');
        $this->assertNotNull($withdrawal);

        $this->deliver($device, $withdrawal);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['message']['data']['type'] === 'ride_offer_withdrawn'
            && $request['message']['data']['offerId'] === (string) $offer->id && ! isset($request['message']['notification']));
    }

    public static function passengerRemovalColumns(): array
    {
        return ['deleted account is inactive' => ['status'], 'soft-deleted passenger' => ['deleted_at']];
    }

    #[Test]
    public function document_delivery_dedupes_retries_but_keeps_two_documents_and_their_visible_tags_separate(): void
    {
        $device = $this->device($this->makeUser()->id, 'documents');
        Http::fake([self::URL => Http::response(['name' => 'accepted'])]);
        foreach (['licence', 'insurance', 'licence'] as $document) {
            $push = new PushPayload('document_expiring', ['document' => $document], 'rider', notificationTag: 'shared', dedupeKey: 'same-event');
            $this->deliver($device, $this->notification($push));
        }

        Http::assertSentCount(2);
        $sent = Http::recorded()->map(fn ($entry) => $entry[0]['message'])->all();
        $this->assertSame('rider_updates', $sent[0]['android']['notification']['channel_id']);
        $this->assertSame('rider_updates', $sent[1]['android']['notification']['channel_id']);
        $this->assertNotSame($sent[0]['android']['notification']['tag'], $sent[1]['android']['notification']['tag']);
        $this->assertSame(['licence', 'insurance'], array_column(array_column($sent, 'data'), 'document'));
        $this->assertSame(2, DB::table('push_delivery_receipts')->whereNotNull('accepted_at')->count());
    }
}
