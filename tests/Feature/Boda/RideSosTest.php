<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\UserType;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideShare;
use App\Models\Boda\BodaRideSos;
use App\Models\Boda\BodaSafetyText;
use App\Models\PlatformNotification;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** POST boda/rides/{ride}/sos and boda/rider/rides/{ride}/sos, and the hand-back isolation of shares and SOS. */
final class RideSosTest extends QueueTestCase
{
    use BodaFixtures;
    use SafetyFixtures;

    private const AT = ['latitude' => -1.2801, 'longitude' => 36.8202, 'accuracy' => 12];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSms();
    }

    #[Test]
    public function someone_elses_ride_is_a_404_and_a_closed_one_a_409_on_each_side(): void
    {
        [, , $ride] = $this->world();
        $this->actAsUser($this->makePassenger());
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->actAsUser($this->makeRider()->user);
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/sos", self::AT)->assertNotFound()->assertJsonPath('reason', 'not_found');

        foreach (['requested', 'completed', 'cancelled', 'no_rider'] as $status) {
            [$passenger, , $closed] = $this->world($status);
            $this->actAsUser($passenger);
            $this->postJson(self::PASSENGER_API."/rides/{$closed->id}/sos", self::AT)->assertStatus(409)
                ->assertExactJson(['error' => 'This ride is not under way.', 'reason' => 'ride_closed', 'status' => $status]);
        }
        foreach (['completed', 'cancelled'] as $status) {
            [, $rider, $closed] = $this->world($status);
            $this->actAsUser($rider->user);
            $this->postJson(self::RIDER_API."/rides/{$closed->id}/sos", self::AT)->assertStatus(409)
                ->assertExactJson(['error' => 'This ride is not under way.', 'reason' => 'wrong_status', 'status' => $status]);
        }

        [$passenger, , $open] = $this->world();
        $this->actAsUser($passenger);
        $this->postJson(self::PASSENGER_API."/rides/{$open->id}/sos", ['latitude' => 91, 'longitude' => 36.82])->assertStatus(400);

        $this->assertSame(0, BodaRideSos::count());
        $this->assertSame(0, PlatformNotification::where('event', 'boda.sos')->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function an_sos_alerts_operations_first_then_texts_every_contact_the_link(): void
    {
        [$passenger, $rider, $ride] = $this->world('in_progress');
        $passenger->forceFill(['firstname' => 'Amina'])->save();
        [$a, $b, $c] = $this->threeContacts($passenger);
        $alertedFirst = [];
        $this->onText = function (HttpRequest $r) use (&$alertedFirst): void {
            $alertedFirst[] = PlatformNotification::where('event', 'boda.sos')->exists();
        };
        $this->actAsUser($passenger);

        $res = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertOk();

        $sos = BodaRideSos::sole();
        $share = BodaRideShare::sole();
        $res->assertExactJson(['sos' => ['id' => $sos->id, 'share' => ['url' => $res->json('sos.share.url')], 'texted' => [$a->id, $b->id, $c->id], 'failed' => []]]);
        $this->assertSame(hash('sha256', $this->tokenOf($res->json('sos.share.url'))), $share->token_hash);
        $this->assertSame(['open', 'passenger', (int) $passenger->id, (int) $rider->id, (int) $share->id, 1, -1.2801, 36.8202, 12.0],
            [$sos->status, $sos->side, $sos->user_id, $sos->rider_id, $sos->share_id, $sos->raised_count, $sos->latitude, $sos->longitude, $sos->accuracy_m]);
        $this->assertSame('testing', $sos->brand);

        $n = PlatformNotification::where('event', 'boda.sos')->sole();
        $this->assertSame(['critical', 'alert', 'boda.sos:'.$sos->id, 1], [$n->severity, $n->delivery_class, $n->dedupe_key, (int) $n->count]);
        $this->assertSame(['ride_id' => (int) $ride->id, 'sos_id' => (int) $sos->id, 'side' => 'passenger', 'raised_count' => 1], $n->data);
        $this->assertSame($n->id, $sos->platform_notification_id);
        $dump = json_encode($n->toArray());
        foreach (['-1.2801', '36.8202', (string) $passenger->phone, '711000001'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }

        $this->assertSame([true, true, true], $alertedFirst);
        $this->assertSame(['254711000001', '254711000002', '254711000003'], $this->textedPhones());
        $this->assertStringStartsWith('SOS from Amina on a Testing boda trip. See where they are: ', $this->texts[0]['message']);
        $this->assertStringEndsWith($res->json('sos.share.url'), $this->texts[0]['message']);
    }

    #[Test]
    public function a_repeat_updates_the_same_sos_and_retexts_only_the_failed(): void
    {
        [$passenger, , $ride] = $this->world('accepted');
        [$a, $b, $c] = $this->threeContacts($passenger);
        $this->failPhones = ['254711000003'];
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/sos";

        $first = $this->postJson($url, self::AT, ['Idempotency-Key' => 'sos-1'])->assertOk();
        $this->assertSame([$a->id, $b->id], $first->json('sos.texted'));
        $this->assertSame([$c->id], $first->json('sos.failed'));

        // The same key: a network retry of one tap, replayed.
        $this->texts = [];
        $this->postJson($url, self::AT, ['Idempotency-Key' => 'sos-1'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame([], $this->texts);
        $this->assertSame(1, BodaRideSos::sole()->raised_count);
        $this->assertSame(1, (int) PlatformNotification::where('event', 'boda.sos')->sole()->count);

        // A new key: the "Try again".
        $second = $this->postJson($url, ['latitude' => -1.29, 'longitude' => 36.83], ['Idempotency-Key' => 'sos-2'])->assertOk();
        $this->assertSame($first->json('sos.id'), $second->json('sos.id'));
        $this->assertSame($first->json('sos.share.url'), $second->json('sos.share.url'));
        $this->assertSame([$a->id, $b->id, $c->id], $second->json('sos.texted'));
        $this->assertSame([], $second->json('sos.failed'));
        $this->assertSame(['254711000003'], $this->textedPhones());

        $sos = BodaRideSos::sole();
        $this->assertSame([2, -1.29, 36.83, null], [$sos->raised_count, $sos->latitude, $sos->longitude, $sos->accuracy_m]);
        $n = PlatformNotification::where('event', 'boda.sos')->sole();
        $this->assertSame(2, (int) $n->count);
        $this->assertSame(2, $n->data['raised_count']);
    }

    #[Test]
    public function an_sos_reuses_a_live_share_and_a_new_link_is_texted_to_everyone_again(): void
    {
        [$passenger, , $ride] = $this->world('in_progress');
        $this->threeContacts($passenger);
        $this->actAsUser($passenger);

        $shared = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk()->json('share.url');
        $this->texts = [];
        $sos = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertOk();
        $this->assertSame($shared, $sos->json('sos.share.url'));
        $this->assertCount(3, $this->texts);   // an SOS text is its own message

        $this->deleteJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk();
        $this->texts = [];
        $again = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertOk();
        $this->assertNotSame($shared, $again->json('sos.share.url'));
        $this->assertSame($sos->json('sos.id'), $again->json('sos.id'));
        $this->assertCount(3, $this->texts);
        $this->assertSame(BodaRideShare::sole()->id, BodaRideSos::sole()->share_id);
    }

    #[Test]
    public function after_ops_resolve_it_a_new_sos_is_a_new_row_texted_to_everyone(): void
    {
        [$passenger, , $ride] = $this->world('in_progress');
        $this->threeContacts($passenger);
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/sos";
        $first = (int) $this->postJson($url, self::AT)->assertOk()->json('sos.id');

        $admin = $this->makeUser(['View Boda', 'Manage Boda']);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/super/boda/sos/{$first}/resolve", ['note' => 'Called, all fine'])->assertOk();

        $this->actAsUser($passenger);
        $this->texts = [];
        $second = (int) $this->postJson($url, self::AT)->assertOk()->json('sos.id');
        $this->assertNotSame($first, $second);
        $this->assertSame(['resolved', 'open'], [BodaRideSos::find($first)->status, BodaRideSos::find($second)->status]);
        $this->assertCount(3, $this->texts);
        $this->assertSame(2, PlatformNotification::where('event', 'boda.sos')->count());
    }

    #[Test]
    public function a_suspended_rider_raises_an_sos_on_their_own_open_ride(): void
    {
        $rider = $this->makeRider(null, 'suspended');
        $ride = $this->rideAcceptedBy($rider, null, 'in_progress');
        [$a] = $this->threeContacts($rider->user);
        $this->actAsUser($rider->user);

        $res = $this->postJson(self::RIDER_API."/rides/{$ride->id}/sos", self::AT)->assertOk();

        $this->assertSame($a->id, $res->json('sos.texted.0'));
        $sos = BodaRideSos::sole();
        $this->assertSame(['rider', (int) $rider->user_id, (int) $rider->id], [$sos->side, $sos->user_id, $sos->rider_id]);
        $this->assertSame((int) $rider->id, BodaRideShare::sole()->rider_id);
    }

    #[Test]
    public function a_hand_back_isolates_the_riders_shares_and_sos(): void
    {
        $passenger = $this->makePassenger();
        $riderA = $this->makeRider();
        $riderB = $this->makeRider();
        $ride = $this->rideAcceptedBy($riderA, $passenger, 'accepted');
        $this->contact($riderA->user, 'A home', '254711000011');
        $this->contact($riderB->user, 'B home', '254711000022');
        $this->contact($passenger, 'P home', '254711000033');

        $this->actAsUser($passenger);
        $pUrl = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk()->json('share.url');

        $this->actAsUser($riderA->user);
        $aUrl = $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertOk()->json('share.url');
        $aSos = (int) $this->postJson(self::RIDER_API."/rides/{$ride->id}/sos", self::AT)->assertOk()->json('sos.id');
        $aRow = BodaRideSos::findOrFail($aSos)->toArray();

        // A hands back; B accepts.
        $ride->forceFill(['rider_id' => null, 'status' => 'requested'])->save();
        $this->getJson('/api/boda/track/'.$this->tokenOf($aUrl))->assertOk()->assertExactJson(['track' => ['status' => 'ended']]);
        $this->getJson('/api/boda/track/'.$this->tokenOf($pUrl))->assertOk()
            ->assertJsonPath('track.ride_status', 'requested')->assertJsonPath('track.rider', null);
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/sos", self::AT)->assertNotFound();
        $ride->forceFill(['rider_id' => $riderB->id, 'status' => 'accepted'])->save();

        $this->actAsUser($riderB->user);
        $bUrl = $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertOk()->json('share.url');
        $bSos = (int) $this->postJson(self::RIDER_API."/rides/{$ride->id}/sos", self::AT)->assertOk()->json('sos.id');

        $this->assertNotSame($aUrl, $bUrl);
        $this->assertNotSame($aSos, $bSos);
        $this->assertSame((int) $riderB->user_id, BodaRideSos::findOrFail($bSos)->user_id);
        $this->assertSame($aRow, BodaRideSos::findOrFail($aSos)->toArray());
        $this->getJson('/api/boda/track/'.$this->tokenOf($bUrl))->assertOk()->assertJsonPath('track.rider.plate', $riderB->plate);
        $this->getJson('/api/boda/track/'.$this->tokenOf($aUrl))->assertOk()->assertExactJson(['track' => ['status' => 'ended']]);
        $this->getJson('/api/boda/track/'.$this->tokenOf($pUrl))->assertOk()->assertJsonPath('track.rider.plate', $riderB->plate);

        // The passenger's own link never changed.
        $this->actAsUser($passenger);
        $this->assertSame($pUrl, $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk()->json('share.url'));
        $this->assertSame(3, BodaRideShare::where('ride_id', $ride->id)->count());
        $this->assertInstanceOf(BodaRide::class, BodaRideSos::findOrFail($bSos)->ride);
    }

    #[Test]
    public function an_sos_is_never_starved_by_share_texts_on_the_user_or_global_caps(): void
    {
        config(['boda.safety.texts_per_user_day' => 1]);
        [$passenger, , $ride] = $this->world('in_progress');
        $this->threeContacts($passenger);
        $this->actAsUser($passenger);
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk()->assertJsonCount(1, 'share.texted');

        $this->texts = [];
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertOk()->assertJsonCount(3, 'sos.texted')->assertJsonPath('sos.failed', []);
        $this->assertCount(3, $this->texts);

        // Everyone's share traffic used up the hour: an SOS still goes out.
        config(['boda.safety.texts_per_user_day' => 30, 'boda.safety.texts_global_hour' => 1]);
        [$other, , $ride2] = $this->world('in_progress');
        $this->threeContacts($other);
        $this->actAsUser($other);
        $this->postJson(self::PASSENGER_API."/rides/{$ride2->id}/share")->assertOk()->assertJsonPath('share.texted', []);
        $this->texts = [];
        $this->postJson(self::PASSENGER_API."/rides/{$ride2->id}/sos", self::AT)->assertOk()->assertJsonCount(3, 'sos.texted');
        $this->assertCount(3, $this->texts);
    }

    #[Test]
    public function sos_texts_have_their_own_caps(): void
    {
        config(['boda.safety.sos_texts_per_user_day' => 2]);
        [$passenger, , $ride] = $this->world('in_progress');
        [$a, $b, $c] = $this->threeContacts($passenger);
        $this->actAsUser($passenger);

        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertOk()
            ->assertJsonPath('sos.texted', [$a->id, $b->id])->assertJsonPath('sos.failed', [$c->id]);
        $this->assertCount(2, $this->texts);
        // Shares still have their own budget.
        $this->texts = [];
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk()->assertJsonCount(3, 'share.texted');
    }

    #[Test]
    public function a_share_revoked_while_operations_are_alerted_never_turns_the_sos_into_a_500(): void
    {
        [$passenger, , $ride] = $this->world('in_progress');
        [$a, $b, $c] = $this->threeContacts($passenger);
        $this->actAsUser($passenger);
        // DELETE share lands after the SOS commits and before its texts are claimed.
        PlatformNotification::created(function (): void {
            BodaRideShare::query()->delete();
        });

        $res = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", self::AT)->assertOk();

        $this->assertSame([], $res->json('sos.texted'));
        $this->assertSame([$a->id, $b->id, $c->id], $res->json('sos.failed'));
        $this->assertSame(1, PlatformNotification::where('event', 'boda.sos')->count());
        $this->assertSame(0, BodaSafetyText::count());
        $this->assertSame([], $this->texts);
    }

    #[Test]
    public function resolving_closes_every_alert_of_the_sos_even_one_raised_after_the_dedupe_window(): void
    {
        [$passenger, , $ride] = $this->world('in_progress');
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/sos";
        $id = (int) $this->postJson($url, self::AT, ['Idempotency-Key' => 'k1'])->assertOk()->json('sos.id');
        $this->travel(121)->minutes();
        $this->postJson($url, self::AT, ['Idempotency-Key' => 'k2'])->assertOk()->assertJsonPath('sos.id', $id);
        $this->assertSame(2, PlatformNotification::where('dedupe_key', 'boda.sos:'.$id)->whereNull('resolved_at')->count());

        $admin = $this->makeUser(['View Boda', 'Manage Boda']);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/super/boda/sos/{$id}/resolve")->assertOk();

        $this->assertSame(0, PlatformNotification::where('dedupe_key', 'boda.sos:'.$id)->whereNull('resolved_at')->count());
        $this->assertSame((int) $admin->id, (int) PlatformNotification::where('dedupe_key', 'boda.sos:'.$id)->value('resolved_by'));
    }

    #[Test]
    public function a_passenger_sos_raised_again_after_a_hand_back_names_the_new_rider(): void
    {
        $passenger = $this->makePassenger();
        $riderA = $this->makeRider();
        $riderB = $this->makeRider();
        $ride = $this->rideAcceptedBy($riderA, $passenger, 'accepted');
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/sos";
        $id = (int) $this->postJson($url, self::AT, ['Idempotency-Key' => 'k1'])->assertOk()->json('sos.id');
        $this->assertSame((int) $riderA->id, BodaRideSos::findOrFail($id)->rider_id);

        $ride->forceFill(['rider_id' => null, 'status' => 'requested'])->save();
        $ride->forceFill(['rider_id' => $riderB->id, 'status' => 'in_progress'])->save();
        $this->postJson($url, self::AT, ['Idempotency-Key' => 'k2'])->assertOk()->assertJsonPath('sos.id', $id);
        $this->assertSame((int) $riderB->id, BodaRideSos::findOrFail($id)->rider_id);

        $admin = $this->makeUser(['View Boda', 'Manage Boda']);
        $admin->forceFill(['type' => UserType::Superadmin])->save();
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/super/boda/sos')->assertOk()->assertJsonPath('sos.0.id', $id)
            ->assertJsonPath('sos.0.rider.id', (int) $riderB->id)->assertJsonPath('sos.0.rider.plate', $riderB->plate);
    }

    #[Test]
    public function the_ledger_and_the_sos_rows_are_indexed_on_their_set_null_foreign_keys(): void
    {
        $leading = fn (string $table): array => array_map(
            fn ($r): string => (string) $r->col,
            \Illuminate\Support\Facades\DB::select("SELECT a.attname AS col FROM pg_index i JOIN pg_class t ON t.oid = i.indrelid JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = i.indkey[0] WHERE t.relname = ?", [$table]),
        );

        $this->assertContains('contact_id', $leading('boda_safety_texts'));
        $this->assertContains('share_id', $leading('boda_ride_sos'));
    }
}
