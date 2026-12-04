<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\UserType;
use App\Models\Boda\BodaApplicantToken;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaRider;
use App\Models\Crew;
use App\Models\RefreshToken;
use App\Models\User;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Sms\BlessedTexts;
use App\Support\StaffCapability;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class SessionReasonTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth/boda';

    private const PHONE = '0798765432';

    private const MSISDN = '254798765432';

    private const SMS_URL = 'https://api.blessedtexts.com/api/sms/v1/sendsms';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBodaFixtures();
        config(['services.blessedtexts.key' => 'test-key-abc', 'services.blessedtexts.sender_id' => 'KOMIUT']);
        BlessedTexts::resetWarning();
        Http::preventStrayRequests();
        Http::fake([self::SMS_URL => Http::response([[
            'status_code' => '1000', 'status_desc' => 'ok', 'message_id' => 1, 'mobile_number' => self::MSISDN,
        ]])]);
    }

    #[Test]
    #[DataProvider('storedPhoneForms')]
    public function a_linked_approved_rider_keeps_the_real_session_and_applicant_token(string $storedPhone): void
    {
        $user = $this->passenger($storedPhone);
        $user->assignRole(Role::findOrCreate(StaffCapability::PASSENGER_ROLE, 'web'));
        $application = $this->approvedFor($user);

        $response = $this->verify();
        $response->assertOk()->assertJsonPath('session_reason', null)->assertJsonMissingPath('reason')
            ->assertJsonPath('session.user.id', $user->id)->assertJsonPath('session.token_type', 'bearer');
        $this->assertSame(['token', 'token_expires_at', 'application', 'session', 'session_reason'], array_keys($response->json()));
        $this->assertSame(1, PersonalAccessToken::count());
        $this->assertSame(1, RefreshToken::count());
        $this->assertApplicantTokenWorks($response, $application);
        $this->as((string) $response->json('session.access_token'))->getJson(self::BASE.'/rider/me')
            ->assertOk()->assertJsonPath('rider.id', $application->rider_id);
    }

    public static function storedPhoneForms(): array
    {
        return ['local' => [self::PHONE], 'international' => [self::MSISDN], 'plus' => ['+'.self::MSISDN]];
    }

    #[Test]
    #[DataProvider('unavailableAccounts')]
    public function an_approved_application_explains_its_unavailable_session(string $change, string $reason): void
    {
        $user = $this->passenger();
        $application = $this->approvedFor($user);
        switch ($change) {
            case 'inactive':
                $user->forceFill(['status' => false])->save();
                break;
            case 'suspended':
                $user->forceFill(['suspended_at' => now()])->save();
                break;
            case 'deleted':
                $user->delete();
                break;
            case 'phone':
                $user->forceFill(['phone' => '0711000222'])->save();
                break;
            case 'driver':
                $user->forceFill(['type' => UserType::Driver])->save();
                break;
            case 'permission':
                $user->givePermissionTo(Permission::findOrCreate('View Boda', 'web'));
                break;
            case 'role':
                $user->assignRole(Role::findOrCreate('Sacco Admin', 'web'));
                break;
            case 'sacco':
                $user->forceFill(['sacco_id' => $this->makeSacco()->id])->save();
                break;
            case 'crew':
                Crew::create([
                    'firstname' => 'Crew', 'lastname' => 'Member', 'id_number' => '12345678',
                    'badge_number' => 'B123', 'phone' => self::PHONE, 'password' => 'unused',
                    'user_id' => $user->id, 'created_by' => $user->id, 'status' => true,
                ]);
                break;
        }

        $response = $this->verify();
        $response->assertOk()->assertJsonPath('session', null)->assertJsonPath('session_reason', $reason)
            ->assertJsonPath('application.status', 'approved')->assertJsonMissingPath('reason');
        $this->assertNoAccountSession();
        $this->assertSame($user->id, $application->fresh()->user_id);
        $this->assertApplicantTokenWorks($response, $application);
        $this->assertNoPrivateAccountFields($response);
    }

    public static function unavailableAccounts(): array
    {
        return [
            'inactive' => ['inactive', 'account_inactive'],
            'suspended' => ['suspended', 'account_inactive'],
            'soft deleted' => ['deleted', 'account_inactive'],
            'changed phone' => ['phone', 'phone_changed'],
            'driver' => ['driver', 'phone_not_eligible'],
            'staff permission' => ['permission', 'phone_not_eligible'],
            'staff role' => ['role', 'phone_not_eligible'],
            'sacco tie' => ['sacco', 'phone_not_eligible'],
            'crew tie' => ['crew', 'phone_not_eligible'],
        ];
    }

    #[Test]
    public function an_approved_application_without_a_linked_account_reports_inactive(): void
    {
        $application = $this->application();
        $application->forceFill(['status' => ApplicationStatus::Approved])->save();

        $response = $this->verify();
        $response->assertOk()->assertJsonPath('session', null)->assertJsonPath('session_reason', 'account_inactive')
            ->assertJsonMissingPath('reason');
        $this->assertNoAccountSession();
        $this->assertApplicantTokenWorks($response, $application);
    }

    #[Test]
    #[DataProvider('pendingStatuses')]
    public function an_unapproved_application_has_no_session_reason(string $status): void
    {
        $application = $this->application();
        $application->forceFill(['status' => $status])->save();

        $response = $this->verify();
        $response->assertOk()->assertJsonPath('session', null)->assertJsonPath('session_reason', null)
            ->assertJsonMissingPath('reason')->assertJsonPath('application.status', $status);
        $this->assertNoAccountSession();
    }

    public static function pendingStatuses(): array
    {
        return [['draft'], ['under_review'], ['needs_fix'], ['rejected']];
    }

    #[Test]
    #[DataProvider('storedPhoneForms')]
    public function a_verified_unlinked_passenger_phone_is_explained_without_linking(string $storedPhone): void
    {
        $user = $this->passenger($storedPhone);
        $originalUser = $user->fresh()->getRawOriginal();

        $response = $this->verify();
        $response->assertOk()->assertJsonPath('reason', 'phone_on_other_account')->assertJsonPath('session_reason', null)
            ->assertJsonPath('session', null)->assertJsonPath('application.status', 'draft');
        $this->assertSame(['token', 'token_expires_at', 'application', 'session', 'session_reason', 'reason'], array_keys($response->json()));
        $application = BodaApplication::sole();
        $this->assertNull($application->user_id);
        $this->assertNull($application->rider_id);
        $this->assertSame(1, User::count());
        $this->assertSame(0, BodaRider::count());
        $this->assertSame($originalUser, $user->fresh()->getRawOriginal());
        $this->assertNoAccountSession();
        $this->assertApplicantTokenWorks($response, $application);
        $this->assertNoPrivateAccountFields($response);
    }

    #[Test]
    public function an_unlinked_approved_application_can_report_the_passenger_phone_conflict(): void
    {
        $this->passenger();
        $application = $this->application();
        $application->forceFill(['status' => ApplicationStatus::Approved])->save();

        $this->verify()->assertOk()->assertJsonPath('reason', 'phone_on_other_account')
            ->assertJsonPath('session_reason', 'phone_on_other_account')->assertJsonPath('session', null);
        $this->assertNull($application->fresh()->user_id);
        $this->assertNoAccountSession();
    }

    #[Test]
    public function an_existing_proven_account_in_another_brand_is_not_an_unlinked_phone_conflict(): void
    {
        $user = $this->passenger();
        $other = $this->application('other');
        $other->forceFill(['status' => ApplicationStatus::Approved, 'user_id' => $user->id])->save();

        $response = $this->verify();
        $response->assertOk()->assertJsonPath('session_reason', null)->assertJsonMissingPath('reason')->assertJsonPath('session', null);
        $current = BodaApplication::where('brand', 'testing')->sole();
        $this->assertNotSame($other->id, $current->id);
        $this->assertNull($current->user_id);
        $this->assertNoAccountSession();
    }

    #[Test]
    public function an_approved_link_does_not_sign_in_another_account_with_a_legacy_phone_variant(): void
    {
        $other = $this->passenger(self::MSISDN);
        $linked = $this->passenger(self::PHONE);
        $this->approvedFor($linked);

        $this->verify()->assertOk()->assertJsonPath('session.user.id', $linked->id)
            ->assertJsonPath('session_reason', null)->assertJsonMissingPath('reason');
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $other->id)->count());
        $this->assertSame(0, RefreshToken::where('user_id', $other->id)->count());
    }

    #[Test]
    public function document_expiry_does_not_prevent_an_approved_rider_from_signing_in(): void
    {
        $application = $this->approvedFor($this->passenger());
        BodaRider::whereKey($application->rider_id)->update(['licence_expires_on' => now()->subDay()->toDateString()]);

        $this->verify()->assertOk()->assertJsonPath('application.ready_to_ride', false)
            ->assertJsonPath('session.user.id', $application->user_id)->assertJsonPath('session_reason', null)
            ->assertJsonMissingPath('reason');
    }

    #[Test]
    #[DataProvider('accountPresence')]
    public function send_invalid_and_expired_otp_responses_do_not_disclose_account_state(bool $known): void
    {
        if ($known) {
            $this->passenger();
        }
        $sent = $this->as()->postJson(self::BASE.'/otp', ['phone' => self::PHONE]);
        $sent->assertStatus(202)->assertExactJson(['sent' => true, 'resend_after' => 30, 'expires_in' => 300]);
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '000001' : '000000';

        $this->as()->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $wrong])
            ->assertStatus(422)->assertExactJson(['error' => 'Incorrect code.', 'reason' => 'otp_invalid']);
        $this->travel(301)->seconds();
        $this->as()->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $code])
            ->assertStatus(422)->assertExactJson(['error' => 'That code has expired. Request a new one.', 'reason' => 'otp_expired']);
        $this->assertSame(0, BodaApplication::count());
        $this->assertSame(0, BodaApplicantToken::count());
        $this->assertNoAccountSession();
    }

    public static function accountPresence(): array
    {
        return ['unknown phone' => [false], 'unlinked passenger phone' => [true]];
    }

    #[Test]
    public function replaying_a_consumed_code_does_not_repeat_account_disclosure_or_mint_a_token(): void
    {
        $this->passenger();
        $this->verify()->assertOk()->assertJsonPath('reason', 'phone_on_other_account');

        $this->as()->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode()])
            ->assertStatus(422)->assertExactJson(['error' => 'That code has expired. Request a new one.', 'reason' => 'otp_expired']);
        $this->assertSame(1, BodaApplicantToken::count());
        $this->assertNoAccountSession();
    }

    private function passenger(string $phone = self::PHONE): User
    {
        $user = $this->makePassenger();
        $user->forceFill(['phone' => $phone])->save();

        return $user;
    }

    private function application(string $brand = 'testing'): BodaApplication
    {
        return app(Applications::class)->firstOrCreate($brand, self::PHONE);
    }

    private function approvedFor(User $user): BodaApplication
    {
        $application = $this->application();
        $application->forceFill([
            'status' => ApplicationStatus::Approved,
            'user_id' => $user->id,
            'rider_id' => $this->makeRider($user)->id,
            'decided_at' => now(),
        ])->save();

        return $application;
    }

    private function as(?string $token = null): self
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($token !== null ? ['Authorization' => 'Bearer '.$token] : []);
    }

    private function verify(): TestResponse
    {
        $this->as()->postJson(self::BASE.'/otp', ['phone' => self::PHONE])->assertStatus(202);

        return $this->as()->postJson(self::BASE.'/otp/verify', ['phone' => self::PHONE, 'code' => $this->lastCode()]);
    }

    private function lastCode(): string
    {
        [$request] = Http::recorded()->last();
        $this->assertSame(1, preg_match('/^(\d{6}) is your /', (string) $request['message'], $matches));

        return $matches[1];
    }

    private function assertNoAccountSession(): void
    {
        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertSame(0, RefreshToken::count());
    }

    private function assertApplicantTokenWorks(TestResponse $response, BodaApplication $application): void
    {
        $this->assertMatchesRegularExpression('/^bap_[A-Za-z0-9]{48}$/', (string) $response->json('token'));
        $this->assertSame(now()->addDays(7)->toIso8601String(), $response->json('token_expires_at'));
        $this->as((string) $response->json('token'))->getJson(self::BASE.'/application')
            ->assertOk()->assertJsonPath('application.id', $application->id);
    }

    private function assertNoPrivateAccountFields(TestResponse $response): void
    {
        foreach (['user', 'user_id', 'roles', 'permissions', 'balance', 'application.user_id', 'application.flags'] as $path) {
            $response->assertJsonMissingPath($path);
        }
    }
}
