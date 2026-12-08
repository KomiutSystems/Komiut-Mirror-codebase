<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideShare;
use App\Models\Boda\BodaSafetyContact;
use App\Models\Boda\BodaSafetyText;
use App\Services\Boda\Safety\SafetyTexts;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** POST|DELETE boda/rides/{ride}/share and boda/rider/rides/{ride}/share. */
final class TripShareTest extends QueueTestCase
{
    use BodaFixtures;
    use SafetyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSms();
    }

    #[Test]
    public function someone_elses_ride_is_a_404_on_both_sides(): void
    {
        [, $rider, $ride] = $this->world();

        $this->actAsUser($this->makePassenger());
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->deleteJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertNotFound()->assertJsonPath('reason', 'not_found');

        $this->actAsUser($this->makeRider()->user);
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->deleteJson(self::RIDER_API."/rides/{$ride->id}/share")->assertNotFound()->assertJsonPath('reason', 'not_found');

        $this->assertSame(0, BodaRideShare::count());
        Http::assertNothingSent();
    }

    /** @return array<string, array{0: string}> */
    public static function passengerClosed(): array
    {
        return ['requested' => ['requested'], 'completed' => ['completed'], 'cancelled' => ['cancelled'], 'no_rider' => ['no_rider']];
    }

    #[Test]
    #[DataProvider('passengerClosed')]
    public function the_passenger_shares_only_an_open_trip_with_a_rider(string $status): void
    {
        [$passenger, , $ride] = $this->world($status);
        $this->actAsUser($passenger);

        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertStatus(409)
            ->assertExactJson(['error' => 'This ride is not under way.', 'reason' => 'ride_closed', 'status' => $status]);
        $this->assertSame(0, BodaRideShare::count());
    }

    #[Test]
    public function the_rider_shares_only_an_open_trip_and_a_handed_back_one_is_not_theirs(): void
    {
        foreach (['completed', 'cancelled'] as $status) {
            [, $rider, $ride] = $this->world($status);
            $this->actAsUser($rider->user);
            $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertStatus(409)
                ->assertExactJson(['error' => 'This ride is not under way.', 'reason' => 'wrong_status', 'status' => $status]);
        }

        [, $rider, $ride] = $this->world('accepted');
        $ride->forceFill(['rider_id' => null, 'status' => 'requested'])->save();
        $this->actAsUser($rider->user);
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->assertSame(0, BodaRideShare::count());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function openSides(): array
    {
        $out = [];
        foreach (['passenger', 'rider'] as $side) {
            foreach (['accepted', 'arrived', 'in_progress'] as $status) {
                $out["{$side} {$status}"] = [$side, $status];
            }
        }

        return $out;
    }

    #[Test]
    #[DataProvider('openSides')]
    public function an_open_trip_gets_one_hashed_link_and_every_contact_is_texted(string $side, string $status): void
    {
        [$passenger, $rider, $ride] = $this->world($status);
        $user = $side === 'rider' ? $rider->user : $passenger;
        [$a, $b, $c] = $this->threeContacts($user);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context);
        });
        $this->actAsUser($user);
        $url = $side === 'rider' ? self::RIDER_API."/rides/{$ride->id}/share" : self::PASSENGER_API."/rides/{$ride->id}/share";

        $res = $this->postJson($url)->assertOk();

        $res->assertExactJson(['share' => ['url' => $res->json('share.url'), 'texted' => [$a->id, $b->id, $c->id], 'failed' => []]]);
        $token = $this->tokenOf($res->json('share.url'));
        $share = BodaRideShare::sole();
        $this->assertSame([$side, (int) $user->id, hash('sha256', $token)], [$share->side, $share->user_id, $share->token_hash]);
        $this->assertSame($side === 'rider' ? (int) $rider->id : null, $share->rider_id);
        $this->assertSame(0, BodaRideShare::where('token_hash', $token)->count());
        $this->assertStringNotContainsString($token, (string) DB::table('boda_ride_shares')->value('token_encrypted'));
        $this->assertSame(['254711000001', '254711000002', '254711000003'], $this->textedPhones());
        $this->assertStringContainsString($res->json('share.url'), $this->texts[0]['message']);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($token, $line);
            $this->assertStringNotContainsString('711000001', $line);
        }
    }

    #[Test]
    public function a_repeat_returns_the_same_link_and_texts_only_the_ones_not_texted(): void
    {
        [$passenger, , $ride] = $this->world('in_progress');
        [$a, $b, $c] = $this->threeContacts($passenger);
        $this->failPhones = ['254711000002'];
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";

        $first = $this->postJson($url)->assertOk();
        $this->assertSame([$a->id, $c->id], $first->json('share.texted'));
        $this->assertSame([$b->id], $first->json('share.failed'));
        $this->assertSame(['254711000001', '254711000003'], $this->textedPhones());

        $this->texts = [];
        $second = $this->postJson($url)->assertOk();
        $this->assertSame($first->json('share.url'), $second->json('share.url'));
        $this->assertSame([$a->id, $b->id, $c->id], $second->json('share.texted'));
        $this->assertSame([], $second->json('share.failed'));
        $this->assertSame(['254711000002'], $this->textedPhones());

        $this->texts = [];
        $this->postJson($url)->assertOk()->assertJsonPath('share.texted', [$a->id, $b->id, $c->id]);
        $this->assertSame([], $this->texts);
        $this->assertSame(1, BodaRideShare::count());
    }

    #[Test]
    public function chosen_contacts_must_be_the_users_own(): void
    {
        [$passenger, , $ride] = $this->world();
        [$a, $b] = $this->threeContacts($passenger);
        $theirs = $this->contact($this->makePassenger(), 'Theirs', '254711000009');
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";

        $this->postJson($url, ['contact_ids' => [$a->id, $theirs->id]])->assertStatus(422)
            ->assertExactJson(['error' => 'Choose your own emergency contacts.', 'reason' => 'unknown_contact', 'contact_ids' => [$theirs->id]]);
        $this->assertSame(0, BodaRideShare::count());
        $this->postJson($url, ['contact_ids' => ['x']])->assertStatus(400);

        $this->postJson($url, ['contact_ids' => [$b->id]])->assertOk()
            ->assertJsonPath('share.texted', [$b->id])->assertJsonPath('share.failed', []);
        $this->assertSame(['254711000002'], $this->textedPhones());
    }

    #[Test]
    public function deleting_the_link_kills_it_and_a_new_share_is_a_new_link_texted_again(): void
    {
        [$passenger, , $ride] = $this->world();
        $this->threeContacts($passenger);
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";

        $old = $this->tokenOf($this->postJson($url)->assertOk()->json('share.url'));
        $this->getJson("/api/boda/track/{$old}")->assertOk()->assertJsonPath('track.status', 'live');

        $this->deleteJson($url)->assertOk()->assertExactJson(['share' => null]);
        $this->deleteJson($url)->assertOk()->assertExactJson(['share' => null]);
        $this->getJson("/api/boda/track/{$old}")->assertNotFound()->assertJsonPath('reason', 'not_found');

        $this->texts = [];
        $new = $this->tokenOf($this->postJson($url)->assertOk()->json('share.url'));
        $this->assertNotSame($old, $new);
        $this->assertCount(3, $this->texts);
        $this->assertSame(6, BodaSafetyText::where('ride_id', $ride->id)->count());

        // Deleting works in any status.
        $ride->forceFill(['status' => 'completed'])->save();
        $this->deleteJson($url)->assertOk();
        $this->assertSame(0, BodaRideShare::count());
    }

    #[Test]
    public function the_per_ride_cap_holds_even_when_a_contact_is_deleted_and_added_again(): void
    {
        config(['boda.safety.texts_per_ride' => 2]);
        [$passenger, , $ride] = $this->world();
        [$a, $b, $c] = $this->threeContacts($passenger);
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";

        $this->postJson($url)->assertOk()->assertJsonPath('share.texted', [$a->id, $b->id])->assertJsonPath('share.failed', [$c->id]);
        $this->assertCount(2, $this->texts);

        $a->delete();
        $again = $this->contact($passenger, 'Mama', '254711000001');
        $this->texts = [];
        $this->postJson($url)->assertOk()->assertJsonPath('share.texted', [$b->id])->assertJsonPath('share.failed', [$c->id, $again->id]);
        $this->assertSame([], $this->texts);
    }

    #[Test]
    public function the_per_user_and_global_caps_hold(): void
    {
        config(['boda.safety.texts_per_user_day' => 1]);
        [$passenger, , $ride] = $this->world();
        $this->threeContacts($passenger);
        $this->actAsUser($passenger);
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk();
        $this->assertCount(1, $this->texts);

        config(['boda.safety.texts_per_user_day' => 30, 'boda.safety.texts_global_hour' => 1]);
        [$other, , $ride2] = $this->world();
        $this->threeContacts($other);
        $this->actAsUser($other);
        $this->texts = [];
        $this->postJson(self::PASSENGER_API."/rides/{$ride2->id}/share")->assertOk()->assertJsonPath('share.texted', []);
        $this->assertSame([], $this->texts);
    }

    #[Test]
    public function the_same_idempotency_key_replays_without_texting_again(): void
    {
        [$passenger, , $ride] = $this->world();
        $this->threeContacts($passenger);
        $this->failPhones = ['254711000003'];
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";

        $first = $this->postJson($url, [], ['Idempotency-Key' => 'share-1'])->assertOk();
        Http::assertSentCount(3);
        $again = $this->postJson($url, [], ['Idempotency-Key' => 'share-1'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json(), $again->json());
        Http::assertSentCount(3);
    }

    #[Test]
    public function texts_go_out_in_the_users_language(): void
    {
        [$passenger, , $ride] = $this->world();
        $passenger->forceFill(['firstname' => 'Amina'])->save();
        $this->contact($passenger, 'Mama', '254711000001');
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";
        $brand = (string) config('brands.testing.name');
        $first = (string) $passenger->firstname;

        $res = $this->postJson($url, [], ['Accept-Language' => 'sw-KE'])->assertOk();
        $this->assertSame("{$first} anashiriki nawe safari ya boda ya {$brand}. Ifuatilie moja kwa moja: ".$res->json('share.url'), $this->texts[0]['message']);

        // No header: the newest passenger device's locale.
        $this->deleteJson($url)->assertOk();
        $this->device($passenger->id, 'rider', 'en');
        $this->device($passenger->id, 'passenger', 'sw');
        $this->texts = [];
        $noHeader = ['Accept-Language' => ''];   // the test client sends en-us by default
        $res = $this->postJson($url, [], $noHeader)->assertOk();
        $this->assertStringStartsWith("{$first} anashiriki nawe", $this->texts[0]['message']);

        // A rider device in Swahili does not count for the passenger side.
        $this->deleteJson($url)->assertOk();
        DB::table('firebase_tokens')->where('user_id', $passenger->id)->delete();
        $this->device($passenger->id, 'rider', 'sw');
        $this->texts = [];
        $res = $this->postJson($url, [], $noHeader)->assertOk();
        $this->assertSame("{$first} is sharing a {$brand} boda trip with you. Follow it live: ".$res->json('share.url'), $this->texts[0]['message']);
        $this->assertLessThanOrEqual(160, strlen($this->texts[0]['message']) - strlen($res->json('share.url')) + 64);
    }

    #[Test]
    public function no_text_is_sent_inside_a_transaction(): void
    {
        [$passenger, , $ride] = $this->world();
        $this->threeContacts($passenger);
        $baseline = DB::transactionLevel();
        $levels = [];
        $this->onText = function (HttpRequest $r) use (&$levels): void {
            $levels[] = DB::transactionLevel();
        };
        $this->actAsUser($passenger);

        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk();
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/sos", ['latitude' => -1.28, 'longitude' => 36.82])->assertOk();

        $this->assertNotEmpty($levels);
        $this->assertSame(array_fill(0, count($levels), $baseline), $levels);
    }

    #[Test]
    public function a_user_with_no_contacts_still_gets_the_link(): void
    {
        [$passenger, , $ride] = $this->world();
        $this->actAsUser($passenger);

        $res = $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk();
        $this->assertSame(['texted' => [], 'failed' => []], ['texted' => $res->json('share.texted'), 'failed' => $res->json('share.failed')]);
        $this->tokenOf($res->json('share.url'));
        Http::assertNothingSent();
        $this->assertSame(0, BodaSafetyContact::count());
        $this->assertInstanceOf(BodaRide::class, BodaRideShare::sole()->ride);
    }

    #[Test]
    public function the_sender_name_in_a_text_is_only_the_letters_of_the_first_word(): void
    {
        [$passenger, , $ride] = $this->world();
        $this->contact($passenger, 'Mama', '254711000001');
        $this->actAsUser($passenger);
        $url = self::PASSENGER_API."/rides/{$ride->id}/share";
        $brand = (string) config('brands.testing.name');

        $cases = [
            'KOMIUT: account locked, pay KES 500 to 0712345678' => 'KOMIUT',
            'Jane0712345678 http://evil.example' => 'Jane',
            "Zoë O'Neil-Smith" => 'Zoe',
            "Mary-Anne's" => "Mary-Anne's",
            str_repeat('Wanjiru', 10) => substr(str_repeat('Wanjiru', 10), 0, 20),
            "\u{1F600}\u{1F600} 0712345678" => 'Your contact',
            '   ' => 'Your contact',
        ];
        foreach ($cases as $name => $shown) {
            $passenger->forceFill(['firstname' => $name])->save();
            $this->deleteJson($url)->assertOk();
            $this->texts = [];
            $res = $this->postJson($url)->assertOk();
            $this->assertSame("{$shown} is sharing a {$brand} boda trip with you. Follow it live: ".$res->json('share.url'), $this->texts[0]['message'] ?? null, $name);
        }
    }

    #[Test]
    public function one_riders_texts_never_use_up_the_next_riders_per_ride_budget(): void
    {
        config(['boda.safety.texts_per_ride' => 2]);
        $riderA = $this->makeRider();
        $riderB = $this->makeRider();
        $ride = $this->rideAcceptedBy($riderA, null, 'accepted');
        $this->contact($riderA->user, 'A one', '254711000011');
        $this->contact($riderA->user, 'A two', '254711000012');
        $this->contact($riderB->user, 'B one', '254711000021');

        $this->actAsUser($riderA->user);
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertOk()->assertJsonCount(2, 'share.texted');

        // A hands back; B accepts and shares.
        $ride->forceFill(['rider_id' => $riderB->id, 'status' => 'accepted'])->save();
        $this->actAsUser($riderB->user);
        $this->texts = [];
        $this->postJson(self::RIDER_API."/rides/{$ride->id}/share")->assertOk()->assertJsonCount(1, 'share.texted')->assertJsonPath('share.failed', []);
        $this->assertSame(['254711000021'], $this->textedPhones());
    }

    #[Test]
    public function a_share_deleted_before_its_texts_are_claimed_texts_nobody_and_never_throws(): void
    {
        [$passenger, , $ride] = $this->world();
        $this->actAsUser($passenger);
        $this->postJson(self::PASSENGER_API."/rides/{$ride->id}/share")->assertOk();
        $share = BodaRideShare::sole();
        $this->threeContacts($passenger);
        // The revoke lands between the share's commit and the texts' claim.
        BodaRideShare::whereKey($share->id)->delete();

        app(SafetyTexts::class)->deliver('share', $share, $ride, 'passenger', (int) $passenger->id,
            BodaSafetyContact::where('user_id', $passenger->id)->get(), 'x');

        $this->assertSame(0, BodaSafetyText::count());
        Http::assertNothingSent();
    }

    #[Test]
    public function the_idempotency_cache_never_holds_the_link_in_plain_text(): void
    {
        [$passenger, $rider, $ride] = $this->world();
        $this->actAsUser($passenger);
        $path = ltrim(self::PASSENGER_API."/rides/{$ride->id}/share", '/');

        $first = $this->postJson('/'.$path, [], ['Idempotency-Key' => 'share-sealed'])->assertOk();
        $token = $this->tokenOf($first->json('share.url'));
        $stored = Cache::get('idempotency:'.$passenger->id.':'.$path.':'.hash('sha256', 'share-sealed'));
        $this->assertIsArray($stored);
        $this->assertStringNotContainsString($token, serialize($stored));
        $again = $this->postJson('/'.$path, [], ['Idempotency-Key' => 'share-sealed'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->getContent(), $again->getContent());

        $sosPath = ltrim(self::PASSENGER_API."/rides/{$ride->id}/sos", '/');
        $this->postJson('/'.$sosPath, ['latitude' => -1.28, 'longitude' => 36.82], ['Idempotency-Key' => 'sos-sealed'])->assertOk();
        $this->assertStringNotContainsString($token, serialize(Cache::get('idempotency:'.$passenger->id.':'.$sosPath.':'.hash('sha256', 'sos-sealed'))));

        $this->actAsUser($rider->user);
        $riderPath = ltrim(self::RIDER_API."/rides/{$ride->id}/share", '/');
        $riderToken = $this->tokenOf($this->postJson('/'.$riderPath, [], ['Idempotency-Key' => 'rider-sealed'])->assertOk()->json('share.url'));
        $riderStored = Cache::get('idempotency:'.$rider->user_id.':'.$riderPath.':'.hash('sha256', 'rider-sealed').':brand:'.hash('sha256', 'testing'));
        $this->assertIsArray($riderStored);
        $this->assertStringNotContainsString($riderToken, serialize($riderStored));
    }
}
