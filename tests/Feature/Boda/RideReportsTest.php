<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\UserType;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideReport;
use App\Models\PlatformNotification;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** POST boda/rides/{ride}/reports: a passenger reporting a problem on an ended ride. */
final class RideReportsTest extends QueueTestCase
{
    use BodaFixtures;

    private const API = '/api/v1/auth/boda';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** @return array{0: User, 1: BodaRide} */
    private function ended(string $status = 'completed'): array
    {
        $passenger = $this->makePassenger();
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, $status);
        $ride->forceFill($status === 'completed' ? ['completed_at' => now()] : ['cancelled_at' => now(), 'cancelled_by' => 'passenger'])->save();
        Sanctum::actingAs($passenger);

        return [$passenger, $ride];
    }

    private function url(BodaRide $ride): string
    {
        return self::API.'/rides/'.$ride->id.'/reports';
    }

    #[Test]
    public function someone_elses_ride_is_a_404(): void
    {
        [, $ride] = $this->ended();
        Sanctum::actingAs($this->makePassenger());

        $this->postJson($this->url($ride), ['reason' => 'other'])->assertNotFound()
            ->assertExactJson(['error' => 'That ride was not found.', 'reason' => 'not_found']);
        $this->postJson(self::API.'/rides/999999/reports', ['reason' => 'other'])->assertNotFound();
        $this->assertSame(0, BodaRideReport::count());
    }

    #[Test]
    public function an_open_ride_or_one_with_no_rider_cannot_be_reported(): void
    {
        foreach (['requested', 'accepted', 'arrived', 'in_progress'] as $status) {
            $passenger = $this->makePassenger();
            $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, $status);
            Sanctum::actingAs($passenger);
            $this->postJson($this->url($ride), ['reason' => 'unsafe'])->assertStatus(409)
                ->assertExactJson(['error' => 'You can report a ride once it has ended.', 'reason' => 'ride_not_ended', 'status' => $status]);
        }

        $passenger = $this->makePassenger();
        $ride = $this->rideAcceptedBy($this->makeRider(), $passenger, 'no_rider');
        $ride->forceFill(['rider_id' => null, 'accepted_at' => null])->save();
        Sanctum::actingAs($passenger);
        $this->postJson($this->url($ride), ['reason' => 'other'])->assertStatus(409)
            ->assertExactJson(['error' => 'This ride never had a rider.', 'reason' => 'not_reportable', 'status' => 'no_rider']);

        $this->assertSame(0, BodaRideReport::count());
    }

    #[Test]
    public function the_window_is_seven_days_after_the_ride_ends(): void
    {
        [, $ride] = $this->ended();
        $this->travel(7)->days();
        $this->postJson($this->url($ride), ['reason' => 'lost_item'])->assertCreated();

        $this->travel(1)->seconds();
        $this->postJson($this->url($ride), ['reason' => 'other'])->assertStatus(409)
            ->assertExactJson(['error' => 'Reports can be made up to 7 days after a ride.', 'reason' => 'report_window_closed']);

        [, $cancelled] = $this->ended('cancelled');
        $this->travel(3)->days();
        $this->postJson($this->url($cancelled), ['reason' => 'paid_more_than_fare'])->assertCreated();

        $this->assertSame(2, BodaRideReport::count());
    }

    #[Test]
    public function the_first_report_is_a_201_with_the_exact_shape(): void
    {
        [$passenger, $ride] = $this->ended();

        $res = $this->postJson($this->url($ride), ['reason' => 'lost_item', 'note' => '  Left a blue umbrella on the bike.  '])->assertCreated();

        $report = BodaRideReport::sole();
        $res->assertExactJson(['report' => [
            'id' => (int) $report->id,
            'ride_id' => (int) $ride->id,
            'reason' => 'lost_item',
            'note' => 'Left a blue umbrella on the bike.',
            'status' => 'open',
            'created_at' => now()->utc()->toIso8601String(),
        ]]);
        $this->assertSame([(int) $passenger->id, 'passenger', 'testing'], [(int) $report->reporter_id, $report->side, $report->brand]);
        // Only unsafe alerts operations.
        $this->assertSame(0, PlatformNotification::where('event', 'boda.report.unsafe')->count());
    }

    #[Test]
    public function a_repeat_returns_the_same_report_and_another_reason_is_a_new_one(): void
    {
        [, $ride] = $this->ended();
        $first = $this->postJson($this->url($ride), ['reason' => 'paid_more_than_fare', 'note' => 'Paid 300'])->assertCreated();

        $again = $this->postJson($this->url($ride), ['reason' => 'paid_more_than_fare', 'note' => 'Something else'])->assertOk();
        $this->assertSame($first->json(), $again->json());
        $this->assertSame('Paid 300', $again->json('report.note'));

        $other = $this->postJson($this->url($ride), ['reason' => 'rude'])->assertStatus(400);
        $other->assertJsonStructure(['errors' => ['reason']]);
        $lost = $this->postJson($this->url($ride), ['reason' => 'lost_item'])->assertCreated();
        $this->assertNotSame($first->json('report.id'), $lost->json('report.id'));
        $this->assertNull($lost->json('report.note'));

        $this->assertSame(2, BodaRideReport::count());
    }

    #[Test]
    public function after_ops_resolve_it_the_same_reason_is_a_new_report(): void
    {
        [, $ride] = $this->ended();
        $first = (int) $this->postJson($this->url($ride), ['reason' => 'other', 'note' => 'One'])->assertCreated()->json('report.id');

        $admin = $this->makeUser(['View Boda', 'Manage Boda']);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/super/boda/reports/{$first}/status", ['status' => 'resolved'])->assertOk()->assertJsonPath('report.status', 'resolved');

        Sanctum::actingAs(User::findOrFail($ride->passenger_id));
        $second = (int) $this->postJson($this->url($ride), ['reason' => 'other', 'note' => 'Two'])->assertCreated()->json('report.id');
        $this->assertNotSame($first, $second);
        $this->assertSame(['resolved', 'open'], BodaRideReport::orderBy('id')->pluck('status')->all());
    }

    #[Test]
    public function the_same_idempotency_key_replays_one_report(): void
    {
        [, $ride] = $this->ended();

        $first = $this->postJson($this->url($ride), ['reason' => 'unsafe'], ['Idempotency-Key' => 'rep-1'])->assertCreated();
        $replay = $this->postJson($this->url($ride), ['reason' => 'unsafe'], ['Idempotency-Key' => 'rep-1'])->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json(), $replay->json());
        $this->assertSame(1, BodaRideReport::count());
        $this->assertSame(1, PlatformNotification::where('event', 'boda.report.unsafe')->count());
    }

    #[Test]
    public function unsafe_alerts_operations_once_without_the_note(): void
    {
        [, $ride] = $this->ended();

        $id = (int) $this->postJson($this->url($ride), ['reason' => 'unsafe', 'note' => 'Call me on 0712345678'])->assertCreated()->json('report.id');
        $this->postJson($this->url($ride), ['reason' => 'unsafe'])->assertOk();

        $n = PlatformNotification::where('event', 'boda.report.unsafe')->sole();
        $this->assertSame(['high', 'review', 'boda.report:'.$id, 1], [$n->severity, $n->delivery_class, $n->dedupe_key, (int) $n->count]);
        $this->assertSame(['ride_id' => (int) $ride->id, 'report_id' => $id, 'rider_id' => (int) $ride->rider_id], $n->data);
        $this->assertSame(['type' => 'boda_ride', 'id' => (string) $ride->id], $n->subject);
        foreach ([$n->title, $n->summary, json_encode($n->data)] as $text) {
            $this->assertStringNotContainsString('0712345678', (string) $text);
        }
    }

    #[Test]
    public function a_bad_reason_or_a_long_note_is_a_400(): void
    {
        [, $ride] = $this->ended();

        $this->postJson($this->url($ride), [])->assertStatus(400)->assertJsonStructure(['errors' => ['reason']]);
        $this->postJson($this->url($ride), ['reason' => 'late'])->assertStatus(400)->assertJsonStructure(['errors' => ['reason']]);
        $this->postJson($this->url($ride), ['reason' => 'other', 'note' => str_repeat('x', 201)])->assertStatus(400)->assertJsonStructure(['errors' => ['note']]);
        $this->postJson($this->url($ride), ['reason' => 'other', 'note' => str_repeat('x', 200)])->assertCreated();

        $this->assertSame(1, BodaRideReport::count());
    }
}
