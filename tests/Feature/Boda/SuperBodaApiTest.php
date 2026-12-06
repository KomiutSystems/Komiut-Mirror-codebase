<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RiderStatus;
use App\Enums\Boda\RideStatus;
use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Models\Boda\BodaTariffChange;
use App\Models\User;
use App\Services\Boda\Pricing;
use App\Services\Boda\RiderLedger;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** The boda console under /api/v1/super/boda: permissions, rider vetting, rides, tariff, ledger. */
final class SuperBodaApiTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/super/boda';

    /** @param  array<int, string>  $permissions */
    private function admin(array $permissions = ['View Boda', 'Manage Boda']): User
    {
        $user = $this->makeUser($permissions);
        $user->forceFill(['type' => UserType::Superadmin])->save();

        return $user;
    }

    private function actAsAdmin(array $permissions = ['View Boda', 'Manage Boda']): User
    {
        $admin = $this->admin($permissions);
        Sanctum::actingAs($admin);

        return $admin;
    }

    // ---- permissions ----------------------------------------------------

    #[Test]
    public function a_super_admin_without_boda_permissions_is_forbidden(): void
    {
        $rider = $this->makeRider(status: 'pending');
        $this->actAsAdmin([]);

        $this->getJson(self::BASE.'/riders')->assertForbidden();
        $this->getJson(self::BASE.'/tariff')->assertForbidden();
        $this->postJson(self::BASE."/riders/{$rider->id}/approve")->assertForbidden();
    }

    #[Test]
    public function a_non_super_admin_holding_both_permissions_is_forbidden(): void
    {
        $rider = $this->makeRider(status: 'pending');
        Sanctum::actingAs($this->makeUser(['View Boda', 'Manage Boda']));

        $this->getJson(self::BASE.'/riders')->assertForbidden();
        $this->postJson(self::BASE."/riders/{$rider->id}/approve")->assertForbidden();
        $this->assertSame(RiderStatus::Pending, $rider->refresh()->status);
    }

    #[Test]
    public function view_boda_reads_everything_but_writes_nothing(): void
    {
        $rider = $this->makeRider(status: 'pending');
        $ride = $this->rideAcceptedBy($this->makeRider());
        $this->actAsAdmin(['View Boda']);

        $this->getJson(self::BASE.'/riders')->assertOk();
        $this->getJson(self::BASE."/riders/{$rider->id}")->assertOk();
        $this->getJson(self::BASE.'/rides')->assertOk();
        $this->getJson(self::BASE."/rides/{$ride->id}")->assertOk();
        $this->getJson(self::BASE.'/tariff')->assertOk();
        $this->getJson(self::BASE."/ledger?rider_id={$rider->id}")->assertOk();

        $this->postJson(self::BASE."/riders/{$rider->id}/approve")->assertForbidden();
        $this->postJson(self::BASE."/riders/{$rider->id}/reject")->assertForbidden();
        $this->putJson(self::BASE.'/tariff', ['base_fare' => 80])->assertForbidden();
        $this->postJson(self::BASE."/riders/{$rider->id}/payouts", ['amount' => 100, 'note' => 'x'])->assertForbidden();
        $this->postJson(self::BASE."/riders/{$rider->id}/adjustments", ['amount' => 100, 'note' => 'x'])->assertForbidden();

        $this->assertSame(RiderStatus::Pending, $rider->refresh()->status);
        $this->assertSame(0, BodaTariffChange::count());
        $this->assertSame(0.0, app(RiderLedger::class)->balance((int) $rider->id));
    }

    #[Test]
    public function manage_boda_alone_writes_but_does_not_read(): void
    {
        $rider = $this->makeRider(status: 'pending');
        $this->actAsAdmin(['Manage Boda']);

        $this->postJson(self::BASE."/riders/{$rider->id}/approve")->assertOk()->assertJsonPath('rider.status', 'approved');
        $this->getJson(self::BASE.'/riders')->assertForbidden();
    }

    // ---- riders ---------------------------------------------------------

    #[Test]
    public function the_rider_list_filters_by_status_and_finds_by_plate_name_or_local_phone(): void
    {
        $pendingUser = $this->makePassenger();
        $pending = $this->makeRider($pendingUser, 'pending');
        $approvedUser = $this->makePassenger();
        $approved = $this->makeRider($approvedUser);
        $this->onlineNearPickup($approved, 1);
        app(RiderLedger::class)->recordAdjustment((int) $approved->id, -45.5, 'test');
        $this->actAsAdmin();

        $this->getJson(self::BASE.'/riders?status=pending')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('riders.0.id', $pending->id)
            ->assertJsonPath('riders.0.online', false);

        $row = $this->getJson(self::BASE.'/riders?status=approved')->assertOk()->json('riders.0');
        $this->assertSame($approved->id, $row['id']);
        $this->assertTrue($row['online']);
        $this->assertTrue($row['fresh']);
        $this->assertSame(-45.5, (float) $row['balance']);
        $this->assertSame($approvedUser->phone, $row['user']['phone']);

        // Plate typed loosely, lowercased and spaced.
        $loose = strtolower(substr($approved->plate, 0, 3).' '.substr($approved->plate, 3));
        $this->getJson(self::BASE.'/riders?q='.urlencode($loose))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('riders.0.id', $approved->id);

        // Stored 2547..., typed 07...
        $local = '0'.substr((string) $pendingUser->phone, 3);
        $this->getJson(self::BASE.'/riders?q='.$local)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('riders.0.id', $pending->id);

        $this->getJson(self::BASE.'/riders?q='.urlencode((string) $approvedUser->firstname))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('riders.0.id', $approved->id);

        $this->getJson(self::BASE.'/riders?status=sleeping')->assertStatus(400)->assertJsonStructure(['errors' => ['status']]);
    }

    #[Test]
    public function a_plate_search_does_not_match_phones_that_share_its_digits(): void
    {
        $plated = $this->makeRider(attrs: ['plate' => 'KBZ777Q']);
        $phoneUser = $this->makePassenger();
        $phoneUser->forceFill(['phone' => '254712777999'])->save();
        $phoned = $this->makeRider($phoneUser);
        $this->actAsAdmin();

        $this->getJson(self::BASE.'/riders?q=kbz777q')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('riders.0.id', $plated->id);
        $this->getJson(self::BASE.'/riders?q=0712777999')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('riders.0.id', $phoned->id);
    }

    #[Test]
    public function the_rider_detail_carries_kyc_presence_balance_and_recent_rides(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 1);
        $ride = $this->rideAcceptedBy($rider);
        $this->actAsAdmin();

        $this->getJson(self::BASE."/riders/{$rider->id}")
            ->assertOk()
            ->assertJsonPath('rider.id', $rider->id)
            ->assertJsonPath('rider.licence_number', $rider->licence_number)
            ->assertJsonPath('rider.national_id', '*****'.substr((string) $rider->national_id, -3))
            ->assertJsonPath('rider.presence.online', true)
            ->assertJsonPath('rider.open_ride_id', $ride->id)
            ->assertJsonPath('rider.recent_rides.0.id', $ride->id)
            ->assertJsonPath('rider.recent_rides.0.passenger.id', $ride->passenger_id)
            ->assertJsonPath('rider.today.rides', 0);

        $this->getJson(self::BASE.'/riders/999999')->assertNotFound()->assertJsonPath('reason', 'not_found');
    }

    #[Test]
    public function the_full_id_number_needs_review_boda_and_is_audited(): void
    {
        $rider = $this->makeRider();
        $this->actAsAdmin(['View Boda']);
        $this->getJson(self::BASE."/riders/{$rider->id}")->assertOk()
            ->assertJsonPath('rider.national_id', '*****'.substr((string) $rider->national_id, -3));
        $this->assertSame(0, AuditLog::where('action', 'boda.rider.national_id_viewed')->count());

        $reviewer = $this->actAsAdmin(['View Boda', 'Review Boda']);
        $this->getJson(self::BASE."/riders/{$rider->id}")->assertOk()
            ->assertJsonPath('rider.national_id', $rider->national_id);
        $log = AuditLog::where('action', 'boda.rider.national_id_viewed')->sole();
        $this->assertSame((string) $rider->id, $log->subject_id);
        $this->assertSame((string) $reviewer->id, $log->actor_id);
    }

    #[Test]
    public function approving_a_pending_rider_stamps_who_and_when_and_is_audited(): void
    {
        $rider = $this->makeRider(status: 'pending');
        $admin = $this->actAsAdmin();

        $this->postJson(self::BASE."/riders/{$rider->id}/approve", ['reason' => 'Docs checked'])
            ->assertOk()
            ->assertJsonPath('rider.status', 'approved')
            ->assertJsonPath('rider.approved_by', $admin->id);

        $rider->refresh();
        $this->assertSame(RiderStatus::Approved, $rider->status);
        $this->assertNull($rider->status_reason);
        $this->assertTrue($rider->approved_at->equalTo(now()));

        $audit = AuditLog::where('action', 'boda.rider.approved')->sole();
        $this->assertSame((string) $admin->id, $audit->actor_id);
        $this->assertSame((string) $rider->id, $audit->subject_id);
        $this->assertEquals(['from' => 'pending', 'to' => 'approved', 'reason' => 'Docs checked'], $audit->data);
    }

    #[Test]
    public function a_rejected_rider_can_be_approved_after_all(): void
    {
        $rider = $this->makeRider(status: 'pending');
        $this->actAsAdmin();

        $this->postJson(self::BASE."/riders/{$rider->id}/reject", ['reason' => 'Licence photo unreadable'])
            ->assertOk()
            ->assertJsonPath('rider.status', 'rejected')
            ->assertJsonPath('rider.status_reason', 'Licence photo unreadable');
        $this->assertNull($rider->refresh()->approved_at);

        $this->postJson(self::BASE."/riders/{$rider->id}/approve")
            ->assertOk()
            ->assertJsonPath('rider.status', 'approved')
            ->assertJsonPath('rider.status_reason', null);

        $this->assertSame(1, AuditLog::where('action', 'boda.rider.rejected')->count());
        $this->assertSame(1, AuditLog::where('action', 'boda.rider.approved')->count());
    }

    #[Test]
    public function suspending_takes_the_rider_offline_and_passes_their_offer_to_the_next_rider(): void
    {
        $near = $this->riderNearPickup(0.3);
        $next = $this->riderNearPickup(1.0);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $this->assertSame($near->id, $offer->rider_id);
        $this->actAsAdmin();

        $this->postJson(self::BASE."/riders/{$near->id}/suspend", ['reason' => 'Complaint under review'])
            ->assertOk()
            ->assertJsonPath('rider.status', 'suspended')
            ->assertJsonPath('rider.status_reason', 'Complaint under review')
            ->assertJsonPath('rider.online', false)
            ->assertJsonPath('open_ride_id', null);

        $this->assertFalse(BodaRiderPresence::findOrFail($near->id)->online);
        $this->assertSame(OfferStatus::Withdrawn, $offer->refresh()->status);
        $this->assertDatabaseHas('boda_offer_withdrawals', ['offer_id' => $offer->id, 'reason' => 'rider_suspended']);
        $this->assertSame($next->id, $this->pendingOffer($ride)?->rider_id);
        $this->assertSame(1, AuditLog::where('action', 'boda.rider.suspended')->count());
    }

    #[Test]
    public function a_rider_suspended_mid_ride_keeps_the_ride_and_can_still_finish_it(): void
    {
        $rider = $this->makeRider();
        $this->onlineNearPickup($rider, 0.2);
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        $this->actAsAdmin();

        $this->postJson(self::BASE."/riders/{$rider->id}/suspend")
            ->assertOk()
            ->assertJsonPath('open_ride_id', $ride->id);

        $this->assertSame(RideStatus::InProgress, $ride->refresh()->status);
        $this->assertSame((int) $rider->id, (int) $ride->rider_id);

        $done = $this->boda()->complete($ride, $rider->refresh());
        $this->assertTrue($done->ok, json_encode($done->body));
        $this->assertSame(RideStatus::Completed, $ride->refresh()->status);
    }

    #[Test]
    public function reinstating_a_suspended_rider_keeps_their_original_approval(): void
    {
        $firstApproved = now()->subDays(10);
        $rider = $this->makeRider(status: 'suspended', attrs: ['approved_at' => $firstApproved, 'status_reason' => 'Complaint']);
        $this->actAsAdmin();

        $this->postJson(self::BASE."/riders/{$rider->id}/reinstate")
            ->assertOk()
            ->assertJsonPath('rider.status', 'approved')
            ->assertJsonPath('rider.status_reason', null);

        $rider->refresh();
        $this->assertTrue($rider->isApproved());
        $this->assertTrue($rider->approved_at->equalTo($firstApproved));
        $this->assertSame(1, AuditLog::where('action', 'boda.rider.reinstated')->count());
    }

    #[Test]
    public function every_move_from_the_wrong_state_is_refused_and_changes_nothing(): void
    {
        $this->actAsAdmin();
        $cases = [
            ['approve', 'approved'], ['approve', 'suspended'],
            ['reject', 'approved'], ['reject', 'rejected'], ['reject', 'suspended'],
            ['suspend', 'pending'], ['suspend', 'suspended'], ['suspend', 'rejected'],
            ['reinstate', 'approved'], ['reinstate', 'pending'], ['reinstate', 'rejected'],
        ];

        foreach ($cases as [$action, $status]) {
            $rider = $this->makeRider(status: $status);

            $this->postJson(self::BASE."/riders/{$rider->id}/{$action}")
                ->assertStatus(409)
                ->assertJsonPath('reason', 'invalid_transition')
                ->assertJsonPath('status', $status);

            $this->assertSame($status, $rider->refresh()->status->value, "{$action} from {$status}");
        }

        $this->assertSame(0, AuditLog::where('action', 'like', 'boda.rider.%')->count());
        $this->postJson(self::BASE.'/riders/999999/approve')->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->postJson(self::BASE.'/riders/1/approve', ['reason' => str_repeat('x', 256)])->assertStatus(400);
    }

    // ---- rides ----------------------------------------------------------

    #[Test]
    public function the_ride_list_filters_by_status_and_nairobi_day(): void
    {
        $rider = $this->makeRider();
        $today = $this->rideAcceptedBy($rider, null, 'completed');
        $old = $this->rideAcceptedBy($this->makeRider(), null, 'cancelled');
        $old->forceFill(['created_at' => now()->subDays(5)])->save();
        $this->actAsAdmin();

        $this->getJson(self::BASE.'/rides')->assertOk()->assertJsonPath('total', 2);
        $this->getJson(self::BASE.'/rides?status=completed')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rides.0.id', $today->id)
            ->assertJsonPath('rides.0.rider.plate', $rider->plate);

        $day = now('Africa/Nairobi')->toDateString();
        $this->getJson(self::BASE."/rides?from={$day}&to={$day}")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rides.0.id', $today->id);
        $this->getJson(self::BASE.'/rides?to='.now('Africa/Nairobi')->subDays(4)->toDateString())
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rides.0.id', $old->id);

        $this->getJson(self::BASE.'/rides?status=flying')->assertStatus(400);
        $this->getJson(self::BASE.'/rides?from=03-12-2026')->assertStatus(400);
    }

    #[Test]
    public function the_ride_detail_lists_every_offer_and_both_parties(): void
    {
        $first = $this->riderNearPickup(0.3);
        $second = $this->riderNearPickup(1.0);
        $passenger = $this->makePassenger();
        $ride = $this->requestRide($passenger);
        $this->boda()->decline($first, $this->pendingOffer($ride));
        $this->boda()->accept($second, $this->pendingOffer($ride));
        $this->actAsAdmin();

        $body = $this->getJson(self::BASE."/rides/{$ride->id}")->assertOk()->json('ride');

        $this->assertSame('accepted', $body['status']);
        $this->assertSame($passenger->phone, $body['passenger']['phone']);
        $this->assertSame($second->id, $body['rider']['id']);
        $this->assertSame(
            [[$first->id, 'declined'], [$second->id, 'accepted']],
            array_map(fn (array $o): array => [$o['rider_id'], $o['status']], $body['offers']),
        );
        $this->assertSame($first->plate, $body['offers'][0]['plate']);

        $this->getJson(self::BASE.'/rides/999999')->assertNotFound()->assertJsonPath('reason', 'not_found');
    }

    // ---- tariff ---------------------------------------------------------

    #[Test]
    public function the_tariff_starts_on_the_defaults_and_a_change_prices_the_next_quote(): void
    {
        $admin = $this->actAsAdmin();
        $pricing = app(Pricing::class);
        $before = $pricing->quote($this->pickupLat, $this->pickupLng, $this->dropoffLat, $this->dropoffLng, 'testing');

        $this->getJson(self::BASE.'/tariff')
            ->assertOk()
            ->assertJsonPath('brand', 'testing')
            ->assertJsonPath('class', 'boda')
            ->assertJsonPath('custom', false)
            ->assertJsonPath('changes', []);

        $this->putJson(self::BASE.'/tariff', ['per_km' => 60, 'base_fare' => 100, 'commission_percent' => 20])
            ->assertOk()
            ->assertJsonPath('custom', true)
            ->assertJsonPath('tariff.per_km', 60)
            ->assertJsonPath('tariff.base_fare', 100)
            ->assertJsonPath('tariff.minimum_fare', 100)
            ->assertJsonPath('changes.0.user.id', $admin->id)
            ->assertJsonPath('changes.0.before', null);

        $after = $pricing->quote($this->pickupLat, $this->pickupLng, $this->dropoffLat, $this->dropoffLng, 'testing');
        $this->assertSame($before['distance_km'], $after['distance_km']);
        // 50 more base, 30 more per road km, rounded to 10.
        $this->assertEqualsWithDelta($before['fare'] + 50 + 30 * $after['distance_km'], $after['fare'], 10.0);
        $this->assertGreaterThan($before['fare'], $after['fare']);
        $this->assertSame(20.0, $pricing->commission(100, 'testing', RideClass::Boda));

        $this->putJson(self::BASE.'/tariff', ['offer_seconds' => 30])
            ->assertOk()
            ->assertJsonPath('tariff.per_km', 60)
            ->assertJsonPath('tariff.offer_seconds', 30)
            ->assertJsonPath('changes.0.before.offer_seconds', 20)
            ->assertJsonPath('changes.0.after.offer_seconds', 30);

        $this->assertSame(2, BodaTariffChange::count());
        $this->assertSame(2, AuditLog::where('action', 'boda.tariff.updated')->count());
    }

    #[Test]
    public function a_tariff_out_of_bounds_is_a_400_and_changes_nothing(): void
    {
        $this->actAsAdmin();

        foreach ([
            ['commission_percent' => 51],
            ['commission_percent' => -1],
            ['search_radius_km' => 0.2],
            ['search_radius_km' => 31],
            ['offer_seconds' => 5],
            ['offer_seconds' => 61],
            ['base_fare' => -10],
            ['per_km' => 'lots'],
            ['minimum_fare' => null],
            [],
            ['class' => 'tuktuk', 'base_fare' => 60],
            ['brand' => 'nobrand', 'base_fare' => 60],
        ] as $body) {
            $this->putJson(self::BASE.'/tariff', $body)->assertStatus(400)->assertJsonStructure(['errors']);
        }

        $this->assertSame(0, BodaTariffChange::count());
    }

    // ---- ledger ---------------------------------------------------------

    #[Test]
    public function a_cash_ride_leaves_the_commission_owed_and_ops_settle_it(): void
    {
        $rider = $this->makeRider();
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        $this->assertTrue($this->boda()->complete($ride, $rider)->ok);
        $admin = $this->actAsAdmin();

        // 200 fare at 15% -> 30 owed.
        $this->getJson(self::BASE."/ledger?rider_id={$rider->id}")
            ->assertOk()
            ->assertJsonPath('balance', -30)
            ->assertJsonPath('entries.0.kind', 'cash_commission')
            ->assertJsonPath('entries.0.ride_id', $ride->id);

        $this->postJson(self::BASE."/riders/{$rider->id}/adjustments", ['amount' => 30, 'note' => 'Commission handed in'])
            ->assertCreated()
            ->assertJsonPath('entry.kind', 'adjustment')
            ->assertJsonPath('entry.amount', 30)
            ->assertJsonPath('entry.created_by', $admin->id)
            ->assertJsonPath('balance', 0);

        $this->postJson(self::BASE."/riders/{$rider->id}/payouts", ['amount' => 100, 'note' => 'Bonus paid by M-Pesa'])
            ->assertCreated()
            ->assertJsonPath('entry.kind', 'payout')
            ->assertJsonPath('entry.amount', -100)
            ->assertJsonPath('balance', -100);

        $this->postJson(self::BASE."/riders/{$rider->id}/adjustments", ['amount' => -12.345, 'note' => 'Correction'])
            ->assertCreated()
            ->assertJsonPath('entry.amount', -12.35);

        $this->getJson(self::BASE."/ledger?rider_id={$rider->id}")
            ->assertOk()
            ->assertJsonPath('balance', -112.35)
            ->assertJsonPath('total', 4);

        $this->getJson(self::BASE."/rides/{$ride->id}")->assertOk()->assertJsonPath('ride.ledger.0.amount', -30);

        $this->assertSame(1, AuditLog::where('action', 'boda.ledger.payout')->count());
        $this->assertSame(2, AuditLog::where('action', 'boda.ledger.adjustment')->count());
    }

    #[Test]
    public function a_payout_must_be_positive_an_adjustment_non_zero_and_both_need_a_note(): void
    {
        $rider = $this->makeRider();
        $this->actAsAdmin();
        $base = self::BASE."/riders/{$rider->id}";

        $this->postJson("{$base}/payouts", ['amount' => 0, 'note' => 'x'])->assertStatus(400);
        $this->postJson("{$base}/payouts", ['amount' => -50, 'note' => 'x'])->assertStatus(400);
        $this->postJson("{$base}/payouts", ['amount' => 0.004, 'note' => 'x'])->assertStatus(400);
        $this->postJson("{$base}/payouts", ['amount' => 50])->assertStatus(400);
        $this->postJson("{$base}/adjustments", ['amount' => 0, 'note' => 'x'])->assertStatus(400);
        $this->postJson("{$base}/adjustments", ['amount' => '0.00', 'note' => 'x'])->assertStatus(400);
        $this->postJson("{$base}/adjustments", ['amount' => 5, 'note' => ''])->assertStatus(400);
        $this->postJson(self::BASE.'/riders/999999/payouts', ['amount' => 5, 'note' => 'x'])->assertNotFound();
        $this->getJson(self::BASE.'/ledger')->assertStatus(400);
        $this->getJson(self::BASE.'/ledger?rider_id=999999')->assertNotFound();

        $this->assertSame(0.0, app(RiderLedger::class)->balance((int) $rider->id));
        $this->assertSame(0, BodaRide::count() + BodaRideOffer::count());
        $this->assertSame(1, BodaRider::count());
    }
}
