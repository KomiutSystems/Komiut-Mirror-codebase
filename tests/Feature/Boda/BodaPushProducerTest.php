<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\NotificationType;
use App\Events\Boda\BodaRideOffered;
use App\Jobs\AdvanceBodaDispatch;
use App\Models\Boda\BodaRide;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\PlatformNotification;
use App\Services\Boda\BodaPushDeliveryGuard;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class BodaPushProducerTest extends QueueTestCase
{
    use BodaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Notification::fake();
        config(['boda.presence_driver' => 'database']);
    }

    #[Test]
    public function offer_metadata_and_localized_copy_use_the_stored_price_and_distances(): void
    {
        $rider = $this->riderNearPickup(0.6);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $notification = Notification::sent($rider->user, PlatformNotification::class)->sole();

        $this->assertSame(NotificationType::Ride, $notification->type);
        $this->assertSame(['fcm'], $notification->channels);
        $push = $notification->push;
        $this->assertSame('ride_offer', $push->type);
        $this->assertSame('rider', $push->audience);
        $this->assertTrue($push->dataOnly);
        $this->assertTrue($push->urgent);
        $this->assertSame([
            'referenceId' => (string) $ride->id,
            'offerId' => (string) $offer->id,
            'expiresAt' => $offer->expires_at->copy()->utc()->toIso8601String(),
        ], $push->data);
        $this->assertSame('offer', $push->condition->kind);
        $this->assertSame($rider->id, $push->condition->riderId);
        $this->assertSame('testing', $push->condition->brand);
        $this->assertTrue($push->expiresAt->equalTo($offer->expires_at));
        $this->assertSame('boda_offer_'.$offer->id, $push->dedupeKey);
        $this->assertSame('boda_offer_'.$offer->id, $push->collapseKey);
        $this->assertSame('boda_offer_'.$offer->id, $push->notificationTag);
        foreach (['en', 'sw', 'fr', null] as $locale) {
            $copy = $notification->fcmFor($locale);
            $this->assertSame('KSh '.number_format($ride->fare).' · '.$ride->pickup_address.' · '.number_format($offer->distance_km * 1000).' m', $copy['title']);
            $this->assertSame(($locale === 'sw' ? 'Kwenda ' : 'To ').$ride->dropoff_address.' · '.number_format($ride->distance_km, 1).' km', $copy['message']);
        }
        Bus::assertDispatched(AdvanceBodaDispatch::class, fn ($job) => $job->afterCommit === true
            && $job->queue === null && $job->delay->equalTo($offer->expires_at->copy()->addSecond()));
        Http::assertNothingSent();
    }

    #[Test]
    public function absent_addresses_use_localized_copy_without_an_english_place_fallback(): void
    {
        $rider = $this->riderNearPickup(0.6);
        $this->requestRide($this->makePassenger(), ['pickup_address' => null, 'dropoff_address' => null]);
        $notification = Notification::sent($rider->user, PlatformNotification::class)->sole();
        $sw = $notification->fcmFor('sw');
        $this->assertStringContainsString('hadi abiria', $sw['title']);
        $this->assertStringStartsWith('Umbali wa safari:', $sw['message']);
        $this->assertStringContainsString('to pickup', $notification->fcmFor('en')['title']);
        Http::assertNothingSent();
    }

    #[Test]
    #[DataProvider('cancellationCauses')]
    public function accepted_ride_cancellation_has_a_five_minute_authoritative_deadline(string $cause): void
    {
        $rider = $this->makeRider(status: 'suspended');
        $ride = $this->rideAcceptedBy($rider);
        $result = $cause === 'passenger' ? $this->boda()->cancelByPassenger($ride)
            : $this->boda()->cancelBySystem($ride, 'support');
        $this->assertTrue($result->ok);
        $ride->refresh();
        $notification = Notification::sent($rider->user, PlatformNotification::class)->sole();
        $push = $notification->push;
        $this->assertSame(NotificationType::Ride, $notification->type);
        $this->assertSame('ride_cancelled', $push->type);
        $this->assertSame(['referenceId' => (string) $ride->id], $push->data);
        $this->assertSame('rider', $push->audience);
        $this->assertTrue($push->urgent);
        $this->assertFalse($push->dataOnly);
        $this->assertSame('cancelled', $push->condition->kind);
        $this->assertNull($push->condition->offerId);
        $this->assertTrue($push->expiresAt->equalTo($ride->cancelled_at->copy()->addMinutes(5)));
        $this->assertNotNull(app(BodaPushDeliveryGuard::class)->deadlineFor($rider->user_id, $push->condition));
        $this->assertSame('Safari imeghairiwa', $notification->fcmFor('sw')['title']);
        $this->assertSame($cause === 'passenger' ? 'Abiria ameghairi safari.' : 'Safari imeghairiwa.', $notification->fcmFor('sw')['message']);
        $this->assertSame($cause === 'passenger' ? 'The passenger cancelled the ride.' : 'The ride was cancelled.', $notification->fcmFor('en')['message']);
        if ($cause === 'system') {
            $passengerNotice = Notification::sent($ride->passenger, PlatformNotification::class)->sole();
            $this->assertSame('passenger', $passengerNotice->push->audience);
            $this->assertSame('ride', $passengerNotice->push->type);
        }
        $this->travel(6)->minutes();
        $this->assertFalse($notification->shouldSend($rider->user, FcmChannel::class));
        $this->assertTrue($notification->shouldSend($rider->user, 'database'));
        $this->assertTrue($notification->shouldSend($rider->user, 'broadcast'));
    }

    public static function cancellationCauses(): array
    {
        return ['passenger cancellation' => ['passenger'], 'system cancellation' => ['system']];
    }

    #[Test]
    public function passenger_lifecycle_notices_are_typed_and_keep_their_copy(): void
    {
        $rider = $this->riderNearPickup(0.6);
        $passenger = $this->makePassenger();
        $ride = $this->acceptedRide($passenger);
        $this->assertTrue($this->boda()->arrived($ride, $rider)->ok);
        $this->assertTrue($this->boda()->start($ride, $rider)->ok);
        $this->assertTrue($this->boda()->complete($ride, $rider)->ok);
        $notices = Notification::sent($passenger, PlatformNotification::class);
        $this->assertCount(4, $notices);
        $this->assertSame(['Rider on the way: '.$rider->plate, 'Your rider has arrived: '.$rider->plate, 'Your trip has started', 'Ride complete'], $notices->pluck('title')->all());
        $this->assertSame(['ride_accepted', 'rider_arrived', 'ride_started', 'ride_completed'], $notices->map(fn ($n) => $n->push->type)->all());
        foreach ($notices as $notice) {
            $this->assertSame(NotificationType::Ride, $notice->type);
            $this->assertSame('passenger', $notice->push->audience);
            $this->assertNull($notice->push->condition);
        }
    }

    #[Test]
    public function support_completion_targets_rider_devices_with_localized_existing_copy(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, status: 'in_progress');
        $this->assertTrue($this->boda()->completeBySystem($ride)->ok);
        $notice = Notification::sent($rider->user, PlatformNotification::class)->sole();
        $this->assertSame('rider', $notice->push->audience);
        $this->assertSame('ride', $notice->push->type);
        $this->assertSame('Ride closed by support', $notice->fcmFor('en')['title']);
        $this->assertSame('Safari imefungwa na usaidizi', $notice->fcmFor('sw')['title']);
        $this->assertNull($notice->push->condition);
    }

    #[Test]
    #[DataProvider('transactionOutcomes')]
    public function offer_broadcast_push_and_advance_wait_for_the_application_transaction(bool $commit): void
    {
        Notification::swap(new ChannelManager($this->app));
        config([
            'queue.default' => 'database',
            'queue.connections.urgent' => array_merge(config('queue.connections.database'), ['queue' => 'urgent']),
        ]);
        Bus::fake()->except([AdvanceBodaDispatch::class, SendQueuedNotifications::class]);
        $rider = $this->riderNearPickup(0.6);
        $passenger = $this->makePassenger();
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $ride = $this->requestRide($passenger);
            $offer = $this->pendingOffer($ride);
            Event::assertNotDispatched(BodaRideOffered::class);
            $this->assertSame(0, DB::table('jobs')->count());
            if ($commit) {
                DB::commit();
            } else {
                DB::rollBack();
            }
            $this->assertSame($level, DB::transactionLevel());
            if (! $commit) {
                Event::assertNotDispatched(BodaRideOffered::class);
                $this->assertSame(0, DB::table('jobs')->count());
                $this->assertFalse(BodaRide::whereKey($ride->id)->exists());

                return;
            }

            Event::assertDispatched(BodaRideOffered::class, fn ($event) => $event->riderUserId === $rider->user_id);
            $jobs = DB::table('jobs')->orderBy('id')->get();
            $this->assertCount(2, $jobs);
            $this->assertSame(['default', 'urgent'], $jobs->pluck('queue')->sort()->values()->all());
            foreach ($jobs as $job) {
                $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
                if ($payload['displayName'] === AdvanceBodaDispatch::class) {
                    $this->assertSame($offer->expires_at->getTimestamp() + 1, (int) $job->available_at);
                    $this->assertSame('default', $job->queue);
                } else {
                    $this->assertSame(PlatformNotification::class, $payload['displayName']);
                    $this->assertSame('urgent', $job->queue);
                }
            }
            Http::assertNothingSent();
        } finally {
            DB::rollBack($level);
        }
    }

    public static function transactionOutcomes(): array
    {
        return ['outer commit' => [true], 'outer rollback' => [false]];
    }
}
