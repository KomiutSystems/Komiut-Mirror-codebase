<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Brands\BrandRegistry;
use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Models\Boda\BodaApplicantToken;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Models\User;
use App\Services\Boda\Onboarding\ApplicantTokens;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\PhotoRejected;
use App\Services\Boda\Onboarding\PhotoStore;
use App\Services\Sms\BlessedTexts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

/**
 * The applicant API (spec §7): OTP to applicant token, the draft, photos,
 * submit and reopen; token isolation from Sanctum both ways; and the
 * passenger session handed out only to an approved, eligible application.
 */
final class ApplicantApiTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/boda';

    private const SMS_URL = 'https://api.blessedtexts.com/api/sms/v1/sendsms';

    private const PHONE = '0798765432';

    private const MSISDN = '254798765432';

    /** An ID number that must never come back to the applicant. */
    private const NATIONAL_ID = '31415926';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBodaFixtures();
        Storage::fake('boda_kyc');
        config(['services.blessedtexts.key' => 'test-key-abc', 'services.blessedtexts.sender_id' => 'KOMIUT']);
        BlessedTexts::resetWarning();
        Http::fake([self::SMS_URL => Http::response([['status_code' => '1000', 'status_desc' => 'ok', 'message_id' => 1, 'mobile_number' => self::MSISDN]])]);
    }

    // ---- helpers ----

    private function application(string $phone = self::PHONE, string $brand = 'testing'): BodaApplication
    {
        return app(Applications::class)->firstOrCreate($brand, $phone);
    }

    private function tokenFor(BodaApplication $application): string
    {
        return app(ApplicantTokens::class)->mint($application)['token'];
    }

    /** @param  array<string, string>  $headers */
    private function as(?string $token, array $headers = []): self
    {
        // Sanctum keeps the resolved user between requests in one test; headers persist too.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders(($token !== null ? ['Authorization' => 'Bearer '.$token] : []) + $headers);
    }

    private function jpeg(int $w = 40, int $h = 30): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 30, 120, 200));
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }

    private function png(int $w = 40, int $h = 30): string
    {
        $img = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function photo(string $bytes = '', string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes !== '' ? $bytes : $this->jpeg());
    }

    private function upload(string $token, string $kind, ?UploadedFile $file = null): TestResponse
    {
        return $this->as($token)->post(self::BASE.'/application/photos/'.$kind, ['photo' => $file ?? $this->photo()], ['Accept' => 'application/json']);
    }

    /** @return array<string, string> key => state */
    private static function states(TestResponse $response): array
    {
        return collect($response->json('application.items'))->pluck('state', 'key')->all();
    }

    private function setStatus(BodaApplication $application, ApplicationStatus $status, array $extra = []): void
    {
        $application->forceFill(['status' => $status] + $extra)->save();
    }

    private function setItem(BodaApplication $application, string $key, ItemState $state, array $extra = []): void
    {
        BodaApplicationItem::where('application_id', $application->id)->where('key', $key)
            ->update(['state' => $state->value] + $extra);
    }

    /** Plate, colour and the three core photos, through the API. */
    private function complete(string $token): void
    {
        $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'kmfa123a', 'colour' => 'red'])->assertOk();
        foreach (['face', 'bike', 'id_front'] as $kind) {
            $this->upload($token, $kind)->assertOk();
        }
    }

    private function lastCode(): string
    {
        [$request] = Http::recorded()->last();
        $this->assertSame(1, preg_match('/^(\d{6}) is your /', (string) $request['message'], $m));

        return $m[1];
    }

    /** An eligible passenger on $phone (stored the way registration stores it). */
    private function passengerOn(string $phone = self::PHONE): User
    {
        $user = $this->makePassenger();
        $user->forceFill(['phone' => $phone])->save();

        return $user;
    }

    /** Approved, linked to $user and a ready rider: set up directly, no review API. */
    private function approvedFor(?User $user): BodaApplication
    {
        $application = $this->application();
        $rider = $user !== null ? $this->makeRider($user) : null;
        $this->setStatus($application, ApplicationStatus::Approved, [
            'user_id' => $user?->id,
            'rider_id' => $rider?->id,
            'decided_at' => now(),
        ]);

        return $application;
    }

    private function sendAndVerify(string $phone = self::PHONE): TestResponse
    {
        $this->as(null)->postJson(self::BASE.'/otp', ['phone' => $phone])->assertStatus(202);

        return $this->as(null)->postJson(self::BASE.'/otp/verify', ['phone' => $phone, 'code' => $this->lastCode()]);
    }

    // ---- OTP over HTTP ----

    #[Test]
    public function otp_send_and_verify_create_a_draft_and_an_applicant_token(): void
    {
        $sent = $this->as(null, ['X-Device-Id' => 'dev-1'])->postJson(self::BASE.'/otp', ['phone' => '+254 798 765 432']);
        $sent->assertStatus(202)->assertExactJson(['sent' => true, 'resend_after' => 30, 'expires_in' => 300]);
        $this->assertDatabaseHas('boda_otp_challenges', ['phone' => self::MSISDN, 'brand' => 'testing', 'device_id' => 'dev-1']);

        $verified = $this->as(null)->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode()]);
        $verified->assertOk()
            ->assertJsonPath('session', null)
            ->assertJsonPath('application.status', 'draft')
            ->assertJsonPath('application.phone', self::PHONE)
            ->assertJsonPath('application.ready_to_ride', false);
        $this->assertSame(['token', 'token_expires_at', 'application', 'session', 'session_reason'], array_keys($verified->json()));
        $token = (string) $verified->json('token');
        $this->assertMatchesRegularExpression('/^bap_[A-Za-z0-9]{48}$/', $token);
        $this->assertSame(now()->addDays(7)->toIso8601String(), $verified->json('token_expires_at'));
        $this->assertSame(['face', 'plate', 'bike', 'id_front', 'licence', 'insurance'], array_column($verified->json('application.items'), 'key'));
        $this->assertSame(['missing'], array_values(array_unique(array_column($verified->json('application.items'), 'state'))));

        $application = BodaApplication::where('phone', self::MSISDN)->firstOrFail();
        $this->assertSame($application->id, $verified->json('application.id'));
        $this->as($token)->getJson(self::BASE.'/application')->assertOk()->assertJsonPath('application.id', $application->id);

        // Verifying again (new code) reaches the same application with a fresh token.
        $this->travel(31)->seconds();
        $again = $this->sendAndVerify();
        $again->assertOk()->assertJsonPath('application.id', $application->id);
        $this->assertNotSame($token, $again->json('token'));
        $this->assertSame(1, BodaApplication::count());
    }

    #[Test]
    public function otp_send_answers_the_same_for_a_known_and_an_unknown_phone(): void
    {
        $this->passengerOn('0711111111');
        $this->application('0711111111');

        $known = $this->as(null)->postJson(self::BASE.'/otp', ['phone' => '0711111111']);
        $unknown = $this->as(null)->postJson(self::BASE.'/otp', ['phone' => '0722222222']);

        $this->assertSame($known->status(), $unknown->status());
        $this->assertSame($known->getContent(), $unknown->getContent());
    }

    #[Test]
    public function otp_errors_have_the_house_shapes(): void
    {
        $this->as(null)->postJson(self::BASE.'/otp', ['phone' => '0201234567'])->assertStatus(400)->assertJsonStructure(['errors' => ['phone']]);
        $this->as(null)->postJson(self::BASE.'/otp', [])->assertStatus(400)->assertJsonStructure(['errors' => ['phone']]);

        $this->as(null)->postJson(self::BASE.'/otp', ['phone' => self::PHONE])->assertStatus(202);
        $tooSoon = $this->as(null)->postJson(self::BASE.'/otp', ['phone' => self::PHONE]);
        $tooSoon->assertStatus(429)->assertJsonPath('reason', 'too_many_requests');
        $this->assertSame('30', $tooSoon->headers->get('Retry-After'));

        $this->as(null)->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => '12'])->assertStatus(400)->assertJsonStructure(['errors' => ['code']]);
        $wrong = $this->lastCode() === '000000' ? '000001' : '000000';
        $this->as(null)->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $wrong])
            ->assertStatus(422)->assertExactJson(['error' => 'Incorrect code.', 'reason' => 'otp_invalid']);
        $this->as(null)->postJson(self::BASE.'/otp/verify', ['phone' => '0733333333', 'code' => '123456'])
            ->assertStatus(422)->assertJsonPath('reason', 'otp_expired');
        $this->assertSame(0, BodaApplication::count(), 'no application before a verified phone');
        $this->assertSame(0, BodaApplicantToken::count());
    }

    #[Test]
    public function otp_send_reports_an_unconfigured_gateway(): void
    {
        config(['services.blessedtexts.key' => null]);

        $this->as(null)->postJson(self::BASE.'/otp', ['phone' => self::PHONE])
            ->assertStatus(503)->assertJsonPath('reason', 'sms_unavailable');
    }

    #[Test]
    public function verify_flags_a_phone_that_belongs_to_staff_without_saying_so(): void
    {
        $staff = $this->makeUser(['View Boda']);
        $staff->forceFill(['phone' => self::PHONE])->save();

        $verified = $this->sendAndVerify();
        $verified->assertOk()->assertJsonPath('session', null);
        $this->assertStringNotContainsString('phone_is_staff_or_crew', (string) $verified->getContent());
        $this->assertTrue(BodaApplication::firstOrFail()->flag('phone_is_staff_or_crew'));
    }

    // ---- session from verify ----

    #[Test]
    public function verify_returns_a_session_for_an_approved_application_with_an_eligible_user(): void
    {
        $user = $this->passengerOn();
        $this->approvedFor($user);

        $verified = $this->sendAndVerify();
        $verified->assertOk()
            ->assertJsonPath('application.status', 'approved')
            ->assertJsonPath('application.ready_to_ride', true)
            ->assertJsonPath('session.user.id', $user->id)
            ->assertJsonPath('session.token_type', 'bearer');
        $this->assertMatchesRegularExpression('/^bap_/', (string) $verified->json('token'));

        // The same keys passenger login returns.
        $login = $this->as(null)->postJson('/api/v1/auth/login', ['phone' => self::PHONE, 'password' => 'password'])->assertOk();
        $this->assertSame(array_keys($login->json()), array_keys($verified->json('session')));

        // And it is a real sign-in.
        $this->as((string) $verified->json('session.access_token'))->getJson(self::BASE.'/rider/me')
            ->assertOk()->assertJsonPath('ready_to_ride', true);
    }

    #[Test]
    public function verify_returns_no_session_unless_approved_and_eligible(): void
    {
        // Draft, with an eligible passenger on the phone.
        $this->passengerOn();
        $this->sendAndVerify()->assertOk()->assertJsonPath('session', null);

        // Approved but no linked user.
        $this->setStatus(BodaApplication::firstOrFail(), ApplicationStatus::Approved);
        $this->travel(31)->seconds();
        $this->sendAndVerify()->assertOk()->assertJsonPath('session', null);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    #[Test]
    public function verify_returns_no_session_for_a_linked_user_who_is_staff_or_moved_number(): void
    {
        $user = $this->passengerOn();
        $this->approvedFor($user);

        $user->givePermissionTo(Permission::findOrCreate('View Boda', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->sendAndVerify()->assertOk()->assertJsonPath('application.status', 'approved')->assertJsonPath('session', null);

        $other = $this->passengerOn('0711000222');
        BodaApplication::query()->update(['user_id' => $other->id]);
        $this->travel(31)->seconds();
        $this->sendAndVerify()->assertOk()->assertJsonPath('session', null);

        $this->assertSame(0, PersonalAccessToken::count());
    }

    // ---- token isolation ----

    #[Test]
    public function an_applicant_token_is_not_a_sign_in(): void
    {
        $token = $this->tokenFor($this->application());

        $this->as($token)->getJson(self::BASE.'/rider/me')->assertStatus(401);
        $this->as($token)->postJson('/api/v1/auth/user')->assertStatus(401);
        $this->as($token)->postJson('/api/v1/auth/profile/update', ['firstname' => 'X'])->assertStatus(401);
    }

    #[Test]
    public function a_sign_in_token_is_not_an_applicant_token(): void
    {
        $user = $this->passengerOn();
        $this->approvedFor($user);
        $plain = $user->createToken('t')->plainTextToken;

        $this->as($plain)->getJson(self::BASE.'/rider/me')->assertOk();
        $this->as($plain)->getJson(self::BASE.'/application')
            ->assertStatus(401)->assertJsonPath('reason', 'applicant_token_invalid');
        $this->as($plain)->postJson(self::BASE.'/application/submit')->assertStatus(401);
        $this->as(null)->getJson(self::BASE.'/application')->assertStatus(401)->assertJsonPath('reason', 'applicant_token_invalid');
    }

    #[Test]
    public function a_stale_crew_plate_session_does_not_block_otp_sign_in(): void
    {
        $crew = $this->makeUser()->createToken('driver-KAA123A', ['crew'])->plainTextToken;
        $this->as($crew)->getJson(self::BASE.'/rider/me')->assertStatus(403)->assertJsonPath('reason', 'crew_session');

        $this->as($crew)->postJson(self::BASE.'/otp', ['phone' => self::PHONE])->assertStatus(202);
        $this->as($crew)->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode()])->assertOk();
    }

    #[Test]
    public function an_expired_revoked_or_other_brand_applicant_token_is_refused(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->as($token)->getJson(self::BASE.'/application')->assertOk();

        // Another brand's app sends the same token.
        config(['brands.other' => ['name' => 'Other', 'connection' => config('database.default'), 'hosts' => ['other.test'], 'app_key' => 'other-app-key', 'features' => []]]);
        $this->app->forgetInstance(BrandRegistry::class);
        $this->as($token, ['X-App-Key' => 'other-app-key'])->getJson(self::BASE.'/application')
            ->assertStatus(401)->assertJsonPath('reason', 'applicant_token_invalid');
        $this->as($token, ['X-App-Key' => 'testing-app-key'])->getJson(self::BASE.'/application')->assertOk();

        app(ApplicantTokens::class)->revoke($token);
        $this->as($token)->getJson(self::BASE.'/application')->assertStatus(401);

        $fresh = $this->tokenFor($application);
        $this->travel(7)->days();
        $this->travel(1)->seconds();
        $this->as($fresh)->getJson(self::BASE.'/application')->assertStatus(401);
    }

    #[Test]
    public function one_applicant_never_sees_another(): void
    {
        $mine = $this->application();
        $theirs = $this->application('0711000333');
        $token = $this->tokenFor($mine);

        $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'KMFA 123A', 'colour' => 'red'])->assertOk()
            ->assertJsonPath('application.id', $mine->id);
        $this->assertNull($theirs->refresh()->plate);
    }

    // ---- plate and colour ----

    #[Test]
    public function put_stores_the_display_plate_and_moves_the_plate_item(): void
    {
        $token = $this->tokenFor($this->application());

        $r = $this->as($token)->putJson(self::BASE.'/application', ['plate' => '  kmfa123a ', 'colour' => 'silver']);
        $r->assertOk()->assertJsonPath('application.plate', 'KMFA 123A')->assertJsonPath('application.colour', 'silver');
        $this->assertSame('in_review', self::states($r)['plate']);

        $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'KAA 1', 'colour' => 'pink'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['plate', 'colour']]);
        $this->as($token)->putJson(self::BASE.'/application', ['plate' => ['KMFA 123A'], 'colour' => 'red'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['plate']]);
    }

    #[Test]
    public function put_is_only_allowed_in_draft_or_needs_fix(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);

        foreach ([ApplicationStatus::UnderReview, ApplicationStatus::Approved, ApplicationStatus::Rejected] as $status) {
            $this->setStatus($application, $status);
            $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'KMFA 123A', 'colour' => 'red'])
                ->assertStatus(409)->assertJsonPath('reason', 'not_editable');
        }
        $this->assertNull($application->refresh()->plate);

        $this->setStatus($application, ApplicationStatus::NeedsFix);
        $this->setItem($application, 'plate', ItemState::Fix, ['reason_en' => 'Unreadable']);
        $r = $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'KMFA 123A', 'colour' => 'red'])->assertOk();
        $this->assertSame('updated', self::states($r)['plate']);
    }

    // ---- photos ----

    #[Test]
    public function jpeg_and_png_uploads_move_the_item_and_replace_the_old_file(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);

        $r = $this->upload($token, 'face');
        $r->assertOk();
        $this->assertSame('in_review', self::states($r)['face']);
        $first = BodaApplicationItem::where('application_id', $application->id)->where('key', 'face')->value('file_path');
        Storage::disk('boda_kyc')->assertExists($first);

        $this->upload($token, 'face', $this->photo($this->png(), 'x.png'))->assertOk();
        $second = BodaApplicationItem::where('application_id', $application->id)->where('key', 'face')->value('file_path');
        $this->assertNotSame($first, $second);
        Storage::disk('boda_kyc')->assertMissing($first);
        Storage::disk('boda_kyc')->assertExists($second);
        $this->assertSame([$second], Storage::disk('boda_kyc')->allFiles());
    }

    #[Test]
    public function decodes_are_limited_per_host_and_a_full_pool_is_429(): void
    {
        config(['boda.onboarding.decode_slots' => 1]);
        $dir = (string) config('boda.onboarding.decode_slot_dir');
        @mkdir($dir, 0775, true);
        $held = fopen($dir.DIRECTORY_SEPARATOR.'slot-0.lock', 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $token = $this->tokenFor($this->application());

        try {
            $r = $this->upload($token, 'face');
            $r->assertStatus(429)->assertJsonPath('reason', 'too_many_requests');
            $this->assertSame('5', $r->headers->get('Retry-After'));
            $this->assertSame([], Storage::disk('boda_kyc')->allFiles());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        $this->upload($token, 'face')->assertOk();
    }

    #[Test]
    public function one_upload_at_a_time_per_application(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $lock = Cache::lock('boda-upload-inflight:'.$application->id, 120);
        $this->assertTrue($lock->get());

        $this->upload($token, 'face')->assertStatus(429)->assertJsonPath('reason', 'upload_busy');
        // Another application is not held up.
        $this->upload($this->tokenFor($this->application('0711000555')), 'face')->assertOk();

        $lock->release();
        $this->upload($token, 'face')->assertOk();
    }

    #[Test]
    public function an_upload_racing_a_verification_or_decision_is_refused_and_leaves_no_file(): void
    {
        $application = $this->application();
        // The controller saw these states; staff changed the row while the photo was processed.
        $stale = BodaApplication::findOrFail($application->id);
        BodaApplication::whereKey($application->id)->update(['licence_verified_at' => now(), 'licence_expires_on' => now()->addYear()->toDateString()]);

        try {
            app(Applications::class)->attachPhoto($stale, 'licence', $this->photo());
            $this->fail('not refused');
        } catch (PhotoRejected $e) {
            $this->assertSame(409, $e->toResult()->status);
            $this->assertSame('not_editable', $e->toResult()->reason());
        }

        $stale = BodaApplication::findOrFail($application->id);
        $this->setStatus($application, ApplicationStatus::Rejected);
        try {
            app(Applications::class)->attachPhoto($stale, 'id_front', $this->photo());
            $this->fail('not refused');
        } catch (PhotoRejected $e) {
            $this->assertSame('not_editable', $e->reason);
        }

        $this->assertSame([], Storage::disk('boda_kyc')->allFiles());
        $this->assertSame(0, BodaApplicationItem::where('application_id', $application->id)->whereNotNull('file_path')->count());
        $this->assertSame('missing', BodaApplicationItem::where('application_id', $application->id)->where('key', 'licence')->first()->state->value);
    }

    #[Test]
    public function a_failed_delete_of_the_replaced_photo_does_not_fail_the_upload(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->upload($token, 'face')->assertOk();
        $first = BodaApplicationItem::where('application_id', $application->id)->where('key', 'face')->value('file_path');

        $this->app->instance(PhotoStore::class, new class extends PhotoStore
        {
            public function deletePath(?string $path): void
            {
                throw new \RuntimeException('s3 down');
            }
        });

        // No throw: the new photo is committed, so the client must not see a 500.
        app(Applications::class)->attachPhoto(BodaApplication::findOrFail($application->id), 'face', $this->photo());
        $second = BodaApplicationItem::where('application_id', $application->id)->where('key', 'face')->value('file_path');
        $this->assertNotSame($first, $second);
        // Left for the nightly unreferenced-file sweep (RetentionTest).
        Storage::disk('boda_kyc')->assertExists($first);
    }

    #[Test]
    public function bad_uploads_are_refused_with_reasons(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);

        $this->upload($token, 'passport')->assertStatus(404)->assertJsonPath('reason', 'not_found');
        $this->upload($token, 'plate')->assertStatus(404);
        $this->as($token)->post(self::BASE.'/application/photos/face', [], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['photo']]);
        $this->upload($token, 'face', $this->photo("<?php echo 'hi'; ?>", 'x.jpg'))
            ->assertStatus(422)->assertJsonPath('reason', 'photo_type');
        $this->upload($token, 'face', $this->photo("GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'x.gif'))
            ->assertStatus(422)->assertJsonPath('reason', 'photo_type');

        $this->assertSame([], Storage::disk('boda_kyc')->allFiles());
        $this->assertSame('missing', BodaApplicationItem::where('application_id', $application->id)->where('key', 'face')->first()->state->value);
    }

    #[Test]
    public function core_photos_follow_the_editability_rules(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);

        $this->setStatus($application, ApplicationStatus::UnderReview);
        $this->upload($token, 'face')->assertStatus(409)->assertJsonPath('reason', 'not_editable');

        $this->setStatus($application, ApplicationStatus::NeedsFix);
        $this->setItem($application, 'face', ItemState::Ok);
        $this->setItem($application, 'bike', ItemState::Fix, ['reason_en' => 'Blurry']);
        $this->upload($token, 'face')->assertStatus(409);
        $r = $this->upload($token, 'bike')->assertOk();
        $this->assertSame('updated', self::states($r)['bike']);
        $this->upload($token, 'bike')->assertOk(); // updated may be replaced again
        $this->assertSame('updated', self::states($this->upload($token, 'bike'))['bike']);

        foreach ([ApplicationStatus::Approved, ApplicationStatus::Rejected] as $status) {
            $this->setStatus($application, $status);
            $this->upload($token, 'id_front')->assertStatus(409);
        }
    }

    #[Test]
    public function documents_can_be_added_after_approval_until_verified(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);

        $this->setStatus($application, ApplicationStatus::UnderReview);
        $this->upload($token, 'licence')->assertOk();

        $this->setStatus($application, ApplicationStatus::Approved);
        $r = $this->upload($token, 'insurance')->assertOk();
        $this->assertSame('in_review', self::states($r)['insurance']);

        $this->setStatus($application, ApplicationStatus::Approved, ['licence_verified_at' => now()]);
        $this->upload($token, 'licence')->assertStatus(409)->assertJsonPath('reason', 'not_editable');
        $this->upload($token, 'insurance')->assertOk();

        $this->setStatus($application, ApplicationStatus::Rejected);
        $this->upload($token, 'insurance')->assertStatus(409);
    }

    #[Test]
    public function uploads_are_limited_per_application_per_hour(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        for ($i = 0; $i < 40; $i++) {
            RateLimiter::hit('boda-upload:'.$application->id, 3600);
        }

        $r = $this->upload($token, 'face');
        $r->assertStatus(429)->assertJsonPath('reason', 'too_many_requests');
        $this->assertGreaterThanOrEqual(1, (int) $r->headers->get('Retry-After'));
        $this->assertSame([], Storage::disk('boda_kyc')->allFiles());

        // Another application has its own allowance.
        $this->upload($this->tokenFor($this->application('0711000444')), 'face')->assertOk();
    }

    #[Test]
    public function a_refused_edit_does_not_use_an_upload_slot(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->setStatus($application, ApplicationStatus::UnderReview);

        $this->upload($token, 'face')->assertStatus(409);
        $this->assertSame(0, RateLimiter::attempts('boda-upload:'.$application->id));
    }

    // ---- what the applicant sees ----

    #[Test]
    public function fix_reasons_follow_accept_language(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->setStatus($application, ApplicationStatus::NeedsFix);
        $this->setItem($application, 'face', ItemState::Fix, ['reason_en' => 'Face not clear', 'reason_sw' => 'Uso hauonekani']);
        $this->setItem($application, 'bike', ItemState::Fix, ['reason_en' => 'Bike cut off']);
        $this->setItem($application, 'id_front', ItemState::Ok, ['reason_en' => 'stale']);

        $item = fn (TestResponse $r, string $key) => collect($r->json('application.items'))->firstWhere('key', $key);

        $sw = $this->as($token, ['Accept-Language' => 'sw-KE,sw;q=0.9'])->getJson(self::BASE.'/application')->assertOk();
        $this->assertSame('Uso hauonekani', $item($sw, 'face')['reason']);
        $this->assertSame('Bike cut off', $item($sw, 'bike')['reason'], 'falls back to English');
        $this->assertArrayNotHasKey('reason', $item($sw, 'id_front'));
        $this->assertArrayNotHasKey('reason', $item($sw, 'plate'));

        $en = $this->as($token, ['Accept-Language' => 'en-GB'])->getJson(self::BASE.'/application')->assertOk();
        $this->assertSame('Face not clear', $item($en, 'face')['reason']);

        $none = $this->as($token, ['Accept-Language' => ''])->getJson(self::BASE.'/application')->assertOk();
        $this->assertSame('Face not clear', $item($none, 'face')['reason']);
    }

    #[Test]
    public function no_response_ever_carries_an_image_url_a_path_or_the_id_number(): void
    {
        $termsUrl = 'https://legal.example.test/rider/terms/v1';
        config(['boda.onboarding.declarations.brands.testing' => [
            'required' => false, 'version' => 'v1', 'url' => $termsUrl,
        ]]);
        $application = $this->application();
        $application->forceFill([
            'national_id' => self::NATIONAL_ID,
            'national_id_hmac' => hash('sha256', 'x'),
            'id_name' => 'Jane Wanjiru',
            'licence_number' => 'DL-777',
        ])->save();
        $token = $this->tokenFor($application);

        $bodies = [];
        $bodies[] = $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'KMFA 123A', 'colour' => 'red'])->getContent();
        foreach (['face', 'bike', 'id_front', 'licence', 'insurance'] as $kind) {
            $bodies[] = $this->upload($token, $kind)->assertOk()->getContent();
        }
        $bodies[] = $this->as($token)->getJson(self::BASE.'/application')->getContent();
        $bodies[] = $this->as($token)->postJson(self::BASE.'/application/submit')->assertOk()->getContent();
        $this->setStatus($application, ApplicationStatus::Rejected);
        $bodies[] = $this->as($token)->postJson(self::BASE.'/application/reopen')->assertOk()->getContent();
        // Minus the random token, which could spell a needle by chance.
        $bodies[] = json_encode(array_diff_key($this->sendAndVerify()->assertOk()->json(), ['token' => 1]));

        foreach ($bodies as $body) {
            // P1B adds one public legal URL. Keep the privacy prohibition for
            // every other field, including all photo/path/identity metadata.
            $payload = json_decode((string) $body, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($termsUrl, $payload['application']['terms_url']);
            unset($payload['application']['terms_url']);
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            foreach ([self::NATIONAL_ID, 'national_id', 'http', 'url', 'file_path', 'applications/', '.bin', 'Jane', 'DL-777', 'flags'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $body);
            }
        }
    }

    // ---- submit ----

    #[Test]
    public function submit_lists_what_is_missing(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);

        $this->as($token)->postJson(self::BASE.'/application/submit')
            ->assertStatus(422)
            ->assertJsonPath('reason', 'incomplete')
            ->assertJsonPath('missing', ['plate', 'colour', 'face', 'bike', 'id_front']);

        $this->as($token)->putJson(self::BASE.'/application', ['plate' => 'KMFA 123A', 'colour' => 'red'])->assertOk();
        $this->upload($token, 'face')->assertOk();
        $this->as($token)->postJson(self::BASE.'/application/submit')
            ->assertStatus(422)->assertJsonPath('missing', ['bike', 'id_front']);
        $this->assertSame(ApplicationStatus::Draft, $application->refresh()->status);
    }

    #[Test]
    public function submit_moves_to_under_review_once(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->complete($token);

        $this->as($token)->postJson(self::BASE.'/application/submit')->assertOk()->assertJsonPath('application.status', 'under_review');
        $application->refresh();
        $this->assertSame(ApplicationStatus::UnderReview, $application->status);
        $this->assertTrue($application->submitted_at->equalTo(now()));

        $this->as($token)->postJson(self::BASE.'/application/submit')
            ->assertStatus(422)->assertJsonPath('reason', 'already_submitted');

        foreach ([ApplicationStatus::Approved, ApplicationStatus::Rejected] as $status) {
            $this->setStatus($application, $status);
            $this->as($token)->postJson(self::BASE.'/application/submit')->assertStatus(409)->assertJsonPath('reason', 'not_editable');
        }
    }

    #[Test]
    public function resubmit_after_needs_fix_needs_every_fix_answered(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->complete($token);
        $this->setStatus($application, ApplicationStatus::NeedsFix);
        $this->setItem($application, 'bike', ItemState::Fix, ['reason_en' => 'Blurry']);

        $this->as($token)->postJson(self::BASE.'/application/submit')
            ->assertStatus(422)->assertJsonPath('reason', 'incomplete')->assertJsonPath('missing', ['bike']);

        $this->upload($token, 'bike')->assertOk();
        $this->as($token)->postJson(self::BASE.'/application/submit')->assertOk()->assertJsonPath('application.status', 'under_review');
    }

    #[Test]
    public function submit_replays_by_idempotency_key_per_applicant(): void
    {
        $mine = $this->application();
        $token = $this->tokenFor($mine);
        $this->complete($token);
        $theirs = $this->tokenFor($this->application('0711000555'));

        $first = $this->as($token, ['Idempotency-Key' => 'tap-1'])->postJson(self::BASE.'/application/submit')->assertOk();
        $retry = $this->as($token, ['Idempotency-Key' => 'tap-1'])->postJson(self::BASE.'/application/submit')->assertOk();
        $this->assertSame('true', $retry->headers->get('Idempotent-Replayed'));
        $this->assertSame($first->getContent(), $retry->getContent());

        // The same key from someone else is their own attempt, never a replay of mine.
        $other = $this->as($theirs, ['Idempotency-Key' => 'tap-1'])->postJson(self::BASE.'/application/submit');
        $other->assertStatus(422)->assertJsonPath('reason', 'incomplete');
        $this->assertSame('false', $other->headers->get('Idempotent-Replayed'));
        $this->assertStringNotContainsString(self::PHONE, (string) $other->getContent());
    }

    #[Test]
    public function submit_sets_the_reviewer_flags(): void
    {
        $application = $this->application();
        $application->forceFill(['reapply_count' => 2])->save();
        $staff = $this->makeUser(['View Boda']);
        $staff->forceFill(['phone' => self::PHONE])->save();
        $this->makeRider(null, 'approved', ['plate' => 'KMFA123A']);
        $token = $this->tokenFor($application);
        $this->complete($token);

        $this->as($token)->postJson(self::BASE.'/application/submit')->assertOk();

        $application->refresh();
        $this->assertTrue($application->flag('frequent_reapply'));
        $this->assertTrue($application->flag('phone_is_staff_or_crew'));
        $this->assertTrue($application->flag('plate_on_active_rider'));
        $this->assertFalse($application->flag('duplicate_id_number'));
    }

    // ---- reopen ----

    #[Test]
    public function reopen_takes_a_rejected_application_back_to_an_empty_draft(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->complete($token);
        $this->as($token)->postJson(self::BASE.'/application/submit')->assertOk();
        $this->assertNotEmpty(Storage::disk('boda_kyc')->allFiles());

        $this->as($token)->postJson(self::BASE.'/application/reopen')->assertStatus(409)->assertJsonPath('reason', 'not_editable');

        $this->setStatus($application, ApplicationStatus::Rejected, ['decided_at' => now(), 'decision_reason' => 'Fake ID']);
        $r = $this->as($token)->postJson(self::BASE.'/application/reopen')->assertOk()->assertJsonPath('application.status', 'draft');
        $this->assertSame(['missing'], array_values(array_unique(array_values(self::states($r)))));
        $this->assertSame([], Storage::disk('boda_kyc')->allFiles());
        $application->refresh();
        $this->assertSame(1, $application->reapply_count);
        $this->assertNull($application->submitted_at);
        $this->assertSame(0, BodaApplicationItem::where('application_id', $application->id)->whereNotNull('file_path')->count());

        // The plate stays typed in, but its item is missing: it must be confirmed again.
        $this->assertSame('KMFA 123A', $r->json('application.plate'));
        $this->as($token)->postJson(self::BASE.'/application/submit')
            ->assertStatus(422)->assertJsonPath('missing', ['plate', 'face', 'bike', 'id_front']);

        $this->as($token)->postJson(self::BASE.'/application/reopen')->assertOk();
        foreach ([ApplicationStatus::NeedsFix, ApplicationStatus::Approved] as $status) {
            $this->setStatus($application, $status);
            $this->as($token)->postJson(self::BASE.'/application/reopen')->assertStatus(409);
        }
    }

    #[Test]
    public function reopen_starts_verified_documents_over_so_they_can_be_sent_again(): void
    {
        $application = $this->application();
        $token = $this->tokenFor($application);
        $this->setStatus($application, ApplicationStatus::Rejected, [
            'licence_number' => 'DL1', 'licence_expires_on' => now()->addYear()->toDateString(), 'licence_verified_at' => now(),
            'insurer' => 'Jubilee', 'insurance_number' => 'INS1', 'insurance_expires_on' => now()->addYear()->toDateString(), 'insurance_verified_at' => now(),
        ]);
        $this->setItem($application, 'licence', ItemState::Ok);

        $this->as($token)->postJson(self::BASE.'/application/reopen')->assertOk();

        $application->refresh();
        foreach (['licence_number', 'licence_expires_on', 'licence_verified_at', 'insurer', 'insurance_number', 'insurance_expires_on', 'insurance_verified_at'] as $field) {
            $this->assertNull($application->getAttribute($field), $field);
        }
        $r = $this->upload($token, 'licence')->assertOk();
        $this->assertSame('in_review', self::states($r)['licence']);
    }
}
