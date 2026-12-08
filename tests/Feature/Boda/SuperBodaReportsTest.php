<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\Boda\BodaRating;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideReport;
use App\Models\Boda\BodaRideSos;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Reports, SOS, shares and rating tags on the boda console: super/boda/reports, rides and riders. */
final class SuperBodaReportsTest extends QueueTestCase
{
    use BodaFixtures;
    use SafetyFixtures;

    private const BASE = '/api/v1/super/boda';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSms();
    }

    /** @param  list<string>  $permissions */
    private function admin(array $permissions = ['View Boda', 'Manage Boda']): User
    {
        $user = $this->makeUser($permissions);
        $user->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($user);

        return $user;
    }

    private function report(BodaRide $ride, string $reason, string $status = 'open', ?string $note = null): BodaRideReport
    {
        return BodaRideReport::create(['brand' => $ride->brand, 'ride_id' => $ride->id, 'reporter_id' => $ride->passenger_id,
            'reason' => $reason, 'note' => $note, 'status' => $status]);
    }

    #[Test]
    public function the_ride_list_flags_open_sos_and_counts_unresolved_reports(): void
    {
        [$passenger, , $live] = $this->world('in_progress');
        [, , $done] = $this->world('completed');
        [, , $quiet] = $this->world('completed');
        $this->actAsUser($passenger);
        $this->postJson(self::PASSENGER_API."/rides/{$live->id}/sos", ['latitude' => -1.28, 'longitude' => 36.82])->assertOk();
        $this->report($done, 'lost_item');
        $this->report($done, 'other', 'in_review');
        $this->report($done, 'unsafe', 'resolved');
        $this->admin(['View Boda']);

        $rides = collect($this->getJson(self::BASE.'/rides')->assertOk()->json('rides'))->keyBy('id');

        $this->assertSame([true, 0], [$rides[$live->id]['sos_open'], $rides[$live->id]['reports_open']]);
        $this->assertSame([false, 2], [$rides[$done->id]['sos_open'], $rides[$done->id]['reports_open']]);
        $this->assertSame([false, 0], [$rides[$quiet->id]['sos_open'], $rides[$quiet->id]['reports_open']]);

        BodaRideSos::query()->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->getJson(self::BASE."/rides/{$live->id}")->assertOk()->assertJsonPath('ride.sos_open', false);
    }

    #[Test]
    public function the_ride_show_has_sos_reports_shares_and_rating_tags_and_never_a_token(): void
    {
        [$passenger, $rider, $ride] = $this->world('in_progress');
        $this->contact($passenger, 'Mama', '254711000001');
        $this->actAsUser($passenger);
        $url = (string) $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk()->json('share.url');
        $sosId = (int) $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", ['latitude' => -1.28, 'longitude' => 36.82, 'accuracy' => 15])
            ->assertOk()->json('sos.id');
        $this->actAsUser($rider->user);
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertOk();
        $ride->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
        BodaRating::create(['brand' => 'testing', 'ride_id' => $ride->id, 'rater' => BodaRating::PASSENGER, 'stars' => 2, 'tags' => ['no_helmet', 'late']]);
        BodaRating::create(['brand' => 'testing', 'ride_id' => $ride->id, 'rater' => BodaRating::RIDER, 'stars' => 5]);
        $report = $this->report($ride, 'lost_item', 'open', 'Umbrella');
        $this->admin(['View Boda']);

        $res = $this->getJson(self::BASE."/rides/{$ride->id}")->assertOk();

        $sos = BodaRideSos::findOrFail($sosId);
        $this->assertSame([[
            'id' => $sosId,
            'side' => 'passenger',
            'status' => 'open',
            'raised_count' => 1,
            'location' => ['lat' => -1.28, 'lng' => 36.82, 'accuracy' => 15],
            'created_at' => $sos->created_at->toIso8601String(),
            'last_raised_at' => $sos->last_raised_at->toIso8601String(),
            'resolved_at' => null,
        ]], $res->json('ride.sos'));
        $this->assertSame([[
            'id' => (int) $report->id,
            'side' => 'passenger',
            'reason' => 'lost_item',
            'note' => 'Umbrella',
            'status' => 'open',
            'created_at' => $report->created_at->toIso8601String(),
            'resolved_at' => null,
        ]], $res->json('ride.reports'));
        $this->assertSame([
            ['side' => 'passenger', 'created_at' => now()->toIso8601String()],
            ['side' => 'rider', 'created_at' => now()->toIso8601String()],
        ], $res->json('ride.shares'));
        $this->assertSame([['no_helmet', 'late'], []], array_column($res->json('ride.ratings'), 'tags'));
        $res->assertJsonPath('ride.sos_open', true)->assertJsonPath('ride.reports_open', 1);

        $body = $res->getContent();
        $this->assertStringNotContainsString('token', $body);
        $this->assertStringNotContainsString(substr($url, -43), $body);
    }

    #[Test]
    public function the_rider_show_counts_each_rating_tag(): void
    {
        $rider = $this->makeRider();
        $other = $this->makeRider();
        foreach ([['late', 'rude'], ['late'], null] as $tags) {
            $ride = $this->rideAcceptedBy($rider, null, 'completed');
            BodaRating::create(['brand' => 'testing', 'ride_id' => $ride->id, 'rater' => BodaRating::PASSENGER, 'stars' => $tags === null ? 5 : 2, 'tags' => $tags]);
        }
        // Not this rider's, and the rider's own rating of a passenger: neither counts.
        $theirs = $this->rideAcceptedBy($other, null, 'completed');
        BodaRating::create(['brand' => 'testing', 'ride_id' => $theirs->id, 'rater' => BodaRating::PASSENGER, 'stars' => 1, 'tags' => ['unsafe_riding']]);
        $this->admin(['View Boda']);

        $this->getJson(self::BASE."/riders/{$rider->id}")->assertOk()
            ->assertJsonPath('rider.rating_tags', ['unsafe_riding' => 0, 'no_helmet' => 0, 'overcharged' => 0, 'rude' => 1, 'late' => 2]);
        $this->getJson(self::BASE."/riders/{$this->makeRider()->id}")->assertOk()
            ->assertJsonPath('rider.rating_tags', ['unsafe_riding' => 0, 'no_helmet' => 0, 'overcharged' => 0, 'rude' => 0, 'late' => 0]);
    }

    #[Test]
    public function view_boda_lists_reports_manage_boda_moves_them_and_others_are_forbidden(): void
    {
        [, , $ride] = $this->world('completed');
        $report = $this->report($ride, 'other');

        $this->admin([]);
        $this->getJson(self::BASE.'/reports')->assertForbidden();
        $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'resolved'])->assertForbidden();

        Sanctum::actingAs($this->makeUser(['View Boda', 'Manage Boda']));
        $this->getJson(self::BASE.'/reports')->assertForbidden();

        $this->admin(['View Boda']);
        $this->getJson(self::BASE.'/reports')->assertOk()->assertJsonPath('reports.0.id', $report->id);
        $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'resolved'])->assertForbidden();
        $this->assertSame('open', $report->refresh()->status);

        $this->admin();
        $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'in_review'])->assertOk()->assertJsonPath('report.status', 'in_review');
        $this->postJson(self::BASE.'/reports/999999/status', ['status' => 'resolved'])->assertNotFound()
            ->assertExactJson(['error' => 'That report was not found.', 'reason' => 'not_found']);
    }

    #[Test]
    public function the_list_has_the_reporter_and_rider_and_filters_by_status_reason_brand_and_rider(): void
    {
        [$passenger, $rider, $ride] = $this->world('completed');
        [, $otherRider, $otherRide] = $this->world('cancelled');
        $lost = $this->report($ride, 'lost_item', 'open', 'Umbrella');
        $this->travel(1)->seconds();
        $unsafe = $this->report($otherRide, 'unsafe', 'in_review');
        $this->travel(1)->seconds();
        $resolved = $this->report($ride, 'other', 'resolved');
        $this->admin(['View Boda']);

        $all = $this->getJson(self::BASE.'/reports')->assertOk();
        $all->assertJsonPath('total', 3)->assertJsonPath('per_page', 20)->assertJsonPath('current_page', 1)->assertJsonPath('last_page', 1);
        $this->assertSame([(int) $resolved->id, (int) $unsafe->id, (int) $lost->id], array_column($all->json('reports'), 'id'));
        $this->assertSame([
            'id' => (int) $lost->id,
            'brand' => 'testing',
            'ride_id' => (int) $ride->id,
            'side' => 'passenger',
            'reason' => 'lost_item',
            'note' => 'Umbrella',
            'status' => 'open',
            'reporter' => ['id' => (int) $passenger->id, 'name' => $passenger->firstname.' User', 'phone' => $passenger->phone],
            'rider' => ['id' => (int) $rider->id, 'plate' => $rider->plate],
            'created_at' => $lost->created_at->toIso8601String(),
            'updated_at' => $lost->updated_at->toIso8601String(),
            'resolved_at' => null,
            'resolved_by' => null,
            'resolution_note' => null,
        ], $all->json('reports.2'));

        $ids = fn (string $q): array => array_column($this->getJson(self::BASE.'/reports?'.$q)->assertOk()->json('reports'), 'id');
        $this->assertSame([(int) $lost->id], $ids('status=open'));
        $this->assertSame([(int) $unsafe->id], $ids('status=in_review'));
        $this->assertSame([(int) $unsafe->id], $ids('reason=unsafe'));
        $this->assertSame([(int) $resolved->id, (int) $lost->id], $ids('rider_id='.$rider->id));
        $this->assertSame([(int) $unsafe->id], $ids('rider_id='.$otherRider->id));
        $this->assertSame([], $ids('brand=komiut'));
        $this->getJson(self::BASE.'/reports?status=closed')->assertStatus(400);
        $this->getJson(self::BASE.'/reports?reason=late')->assertStatus(400);

        // A ride with no rider lists rider null.
        $noRider = BodaRide::findOrFail($otherRide->id);
        $noRider->forceFill(['rider_id' => null])->save();
        $this->assertNull(collect($this->getJson(self::BASE.'/reports?reason=unsafe')->json('reports'))->first()['rider']);
    }

    #[Test]
    public function resolving_is_final_idempotent_and_audited(): void
    {
        [, , $ride] = $this->world('completed');
        $report = $this->report($ride, 'paid_more_than_fare', 'open', 'Paid 300');
        $admin = $this->admin();

        $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'open'])->assertStatus(400);
        $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'resolved', 'note' => str_repeat('x', 501)])->assertStatus(400);

        $res = $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'resolved', 'note' => 'Refunded the difference'])->assertOk();
        $res->assertJsonPath('report.status', 'resolved')->assertJsonPath('report.resolved_by', $admin->id)
            ->assertJsonPath('report.resolution_note', 'Refunded the difference')
            ->assertJsonPath('report.resolved_at', now()->toIso8601String());

        $again = $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'resolved', 'note' => 'Other'])->assertOk();
        $this->assertSame($res->json(), $again->json());
        $this->postJson(self::BASE."/reports/{$report->id}/status", ['status' => 'in_review'])->assertStatus(409)
            ->assertExactJson(['error' => 'This report is resolved and cannot be moved to in_review.', 'reason' => 'invalid_transition', 'status' => 'resolved']);

        $audit = AuditLog::where('action', 'boda.report.status')->sole();
        $this->assertSame(['boda_ride_report', (string) $report->id, 'testing'], [$audit->subject_type, $audit->subject_id, $audit->brand]);
        $this->assertStringNotContainsString('Refunded', json_encode($audit->toArray()));
        $this->assertStringNotContainsString('Paid 300', json_encode($audit->toArray()));
    }
}
