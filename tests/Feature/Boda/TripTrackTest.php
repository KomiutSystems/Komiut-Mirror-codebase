<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Brands\BrandRegistry;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Models\User;
use App\Services\Boda\Safety\TripShares;
use App\Support\Http\SecretPath;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** The public side of a share link: GET /api/boda/track/{token} and the /t/{token} page. */
final class TripTrackTest extends QueueTestCase
{
    use BodaFixtures;
    use SafetyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSms();
    }

    /** A passenger share on a ride of $rider in $status: the token. */
    private function shared(BodaRider $rider, User $passenger, string $status = 'accepted', string $side = 'passenger'): array
    {
        $ride = $this->rideAcceptedBy($rider, $passenger, $status);
        $ride->forceFill(['pickup_address' => 'Kencom', 'dropoff_address' => 'Westlands'])->save();
        [, $token] = DB::transaction(fn (): array => app(TripShares::class)->ensure($ride, $side, $side === 'rider' ? (int) $rider->user_id : (int) $passenger->id, $side === 'rider' ? (int) $rider->id : null));

        return [$ride, $token];
    }

    #[Test]
    public function an_unknown_or_malformed_token_is_a_404(): void
    {
        $this->getJson('/api/boda/track/'.str_repeat('a', 43))->assertNotFound()
            ->assertExactJson(['error' => 'That link was not found.', 'reason' => 'not_found'])
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->getJson('/api/boda/track/short')->assertNotFound();
        $this->getJson('/api/boda/track/'.str_repeat('a', 42).'!')->assertNotFound();
    }

    #[Test]
    public function a_live_link_shows_the_rider_the_position_and_the_two_points_and_nothing_else(): void
    {
        $riderUser = $this->makePassenger();
        $riderUser->forceFill(['firstname' => 'Otieno', 'lastname' => 'Juma'])->save();
        $rider = $this->makeRider($riderUser);
        $this->onlineAt($rider, -1.28, 36.82);
        DB::table('boda_rider_presence')->where('rider_id', $rider->id)->update(['heading' => 90]);
        $passenger = $this->makePassenger();
        [$ride, $token] = $this->shared($rider, $passenger);

        $res = $this->getJson("/api/boda/track/{$token}")->assertOk();

        $res->assertExactJson(['track' => [
            'status' => 'live',
            'ride_status' => 'accepted',
            'rider' => ['first_name' => 'Otieno', 'plate' => $rider->plate, 'bike' => ['make' => 'Honda', 'model' => 'Ace 125', 'color' => 'Red']],
            'position' => ['lat' => -1.28, 'lng' => 36.82, 'heading' => 90, 'recorded_at' => now()->utc()->toIso8601String()],
            'pickup' => ['lat' => $this->pickupLat, 'lng' => $this->pickupLng, 'address' => 'Kencom'],
            'dropoff' => ['lat' => $this->dropoffLat, 'lng' => $this->dropoffLng, 'address' => 'Westlands'],
        ]]);
        $body = $res->getContent();
        foreach ([(string) $riderUser->phone, (string) $passenger->phone, (string) $passenger->firstname, 'Juma', 'fare'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $res->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
    }

    #[Test]
    public function a_passenger_link_during_a_new_search_is_live_with_no_rider(): void
    {
        [$ride, $token] = $this->shared($this->riderNearPickup(0.5), $this->makePassenger());
        $ride->forceFill(['rider_id' => null, 'status' => 'requested'])->save();

        $this->getJson("/api/boda/track/{$token}")->assertOk()
            ->assertJsonPath('track.status', 'live')->assertJsonPath('track.ride_status', 'requested')
            ->assertJsonPath('track.rider', null)->assertJsonPath('track.position', null);
    }

    #[Test]
    public function a_riders_link_ends_when_they_hand_the_ride_back(): void
    {
        $rider = $this->riderNearPickup(0.5);
        [$ride, $token] = $this->shared($rider, $this->makePassenger(), 'accepted', 'rider');
        $this->getJson("/api/boda/track/{$token}")->assertOk()->assertJsonPath('track.status', 'live');

        $ride->forceFill(['rider_id' => $this->makeRider()->id])->save();
        $this->getJson("/api/boda/track/{$token}")->assertOk()->assertExactJson(['track' => ['status' => 'ended']]);
    }

    #[Test]
    public function a_finished_ride_reads_ended_and_nothing_more(): void
    {
        foreach (['completed', 'cancelled', 'no_rider'] as $status) {
            [$ride, $token] = $this->shared($this->makeRider(), $this->makePassenger(), 'in_progress');
            $ride->forceFill(['status' => $status])->save();
            $this->getJson("/api/boda/track/{$token}")->assertOk()->assertExactJson(['track' => ['status' => 'ended']])
                ->assertHeader('Referrer-Policy', 'no-referrer');
        }
    }

    #[Test]
    public function another_brands_host_does_not_resolve_the_link(): void
    {
        config(['brands.komiut' => ['name' => 'Komiut', 'connection' => config('database.default'), 'hosts' => ['komiut.test'], 'app_key' => 'k-key', 'features' => []]]);
        $this->app->forgetInstance(BrandRegistry::class);
        [$ride, $token] = $this->shared($this->makeRider(), $this->makePassenger());
        DB::table('boda_ride_shares')->update(['brand' => 'safiri']);

        $this->getJson("http://komiut.test/api/boda/track/{$token}")->assertNotFound()->assertJsonPath('reason', 'not_found');
        // An unbranded host (e.g. api.*) still serves it.
        $this->getJson("http://api.elsewhere.test/api/boda/track/{$token}")->assertOk()->assertJsonPath('track.status', 'live');

        DB::table('boda_ride_shares')->update(['brand' => 'komiut']);
        $this->getJson("http://komiut.test/api/boda/track/{$token}")->assertOk()->assertJsonPath('track.status', 'live');
        $this->assertInstanceOf(BodaRide::class, $ride);
    }

    #[Test]
    public function the_track_endpoint_is_throttled(): void
    {
        $token = str_repeat('z', 43);
        for ($i = 0; $i < 30; $i++) {
            $this->getJson("/api/boda/track/{$token}")->assertNotFound();
        }
        $this->getJson("/api/boda/track/{$token}")->assertStatus(429);
    }

    #[Test]
    public function the_trip_page_is_plain_html_with_no_cookie(): void
    {
        $rider = $this->riderNearPickup(0.5);
        [$ride, $token] = $this->shared($rider, $this->makePassenger());

        $page = $this->get("/t/{$token}")->assertOk();
        $html = (string) $page->getContent();
        $this->assertStringContainsString($rider->plate, $html);
        $this->assertStringContainsString('Rider on the way to pickup', $html);
        $this->assertStringContainsString('<meta http-equiv="refresh" content="10">', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertNull($page->headers->get('Set-Cookie'));
        $this->assertSame([], $page->headers->getCookies());
        $page->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString("default-src 'none'", (string) $page->headers->get('Content-Security-Policy'));

        $missing = $this->get('/t/'.str_repeat('q', 43))->assertNotFound();
        $this->assertStringContainsString('This link is not valid.', (string) $missing->getContent());
        $this->assertSame([], $missing->headers->getCookies());

        $ride->forceFill(['status' => 'completed'])->save();
        $ended = $this->get("/t/{$token}")->assertOk();
        $this->assertStringContainsString('This trip has ended.', (string) $ended->getContent());
        $this->assertStringNotContainsString($rider->plate, (string) $ended->getContent());
        $this->assertStringNotContainsString('http-equiv="refresh"', (string) $ended->getContent());
    }

    #[Test]
    public function share_links_default_to_the_brand_apex_never_the_dashboard(): void
    {
        $config = require base_path('config/boda.php');
        $urls = $config['safety']['share_urls'];
        if (env('KOMIUT_BODA_SHARE_URL') === null) {
            $this->assertSame('https://komiut.com', $urls['komiut']);
        }
        if (env('SAFIRI_BODA_SHARE_URL') === null) {
            $this->assertSame('https://2safiri.co.ke', $urls['safiri']);
        }
        $this->assertStringNotContainsString('DASHBOARD', (string) file_get_contents(base_path('config/boda.php')));
    }

    #[Test]
    public function share_tokens_are_masked_in_logged_paths(): void
    {
        $token = str_repeat('Ab_-', 10).'xyz';
        $this->assertSame('/t/***', SecretPath::redact('/t/'.$token));
        $this->assertSame('t/***', SecretPath::redact('t/'.$token));
        $this->assertSame('/api/boda/track/***', SecretPath::redact('/api/boda/track/'.$token));
        $this->assertSame('api/boda/track/***?x=1', SecretPath::redact('api/boda/track/'.$token.'?x=1'));
        $this->assertSame('/api/v1/auth/boda/rides/12/share', SecretPath::redact('/api/v1/auth/boda/rides/12/share'));
        $this->assertSame('/api/v1/auth/boda/rides/current', SecretPath::redact('/api/v1/auth/boda/rides/current'));
    }

    #[Test]
    public function nginx_writes_no_error_log_for_a_share_token_on_any_hop(): void
    {
        $token = str_repeat('a', 43);
        foreach (['prod', 'staging'] as $env) {
            $servers = preg_split('/^server \{/m', (string) file_get_contents(base_path("Docker/{$env}/nginx.conf")));
            array_shift($servers);
            $this->assertNotEmpty($servers);
            foreach ($servers as $i => $server) {
                preg_match_all('/^\s*location ~ (\S+) \{(.*?)^\s*\}/ms', $server, $locations, PREG_SET_ORDER);
                foreach (['/t/'.$token, '/api/boda/track/'.$token] as $uri) {
                    $hit = null;
                    foreach ($locations as [, $re, $body]) {
                        if (preg_match('#'.$re.'#', $uri) === 1) {
                            $hit = $body;
                            break;
                        }
                    }
                    $where = "{$env} server {$i} {$uri}";
                    $this->assertNotNull($hit, $where);
                    // php directly: a try_files hop lands in the generic .php location, which logs.
                    $this->assertMatchesRegularExpression('/^\s*error_log \/dev\/null;/m', $hit, $where);
                    $this->assertMatchesRegularExpression('/^\s*fastcgi_pass /m', $hit, $where);
                    $this->assertStringContainsString('SCRIPT_FILENAME $document_root/index.php;', $hit, $where);
                    $this->assertStringNotContainsString('try_files', $hit, $where);
                }
            }
        }
    }
}
