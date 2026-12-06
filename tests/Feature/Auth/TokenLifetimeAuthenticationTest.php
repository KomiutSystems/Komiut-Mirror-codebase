<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\UserType;
use App\Models\Boda\BodaOtpChallenge;
use App\Models\Crew;
use App\Models\FirebaseToken;
use App\Models\PersonalAccessToken;
use App\Models\RefreshToken;
use App\Models\User;
use App\Services\Auth\TokenPair;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\Hmac;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class TokenLifetimeAuthenticationTest extends QueueTestCase
{
    use BodaFixtures;

    private const BASE = '/api/v1/auth';

    private Carbon $issuedAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->issuedAt = Carbon::parse('2026-12-05T09:00:00Z');
        $this->travelTo($this->issuedAt);
        // A cached test guard or password-login session must never satisfy an expiry check.
        config(['sanctum.guard' => []]);
        $this->withoutMiddleware(ThrottleRequests::class);
        Http::preventStrayRequests();
    }

    #[Test]
    #[DataProvider('mobileAccounts')]
    public function ordinary_app_tokens_authenticate_after_a_day_until_the_seven_day_boundary(string $kind): void
    {
        $user = $this->mobileUser($kind);
        $pair = TokenPair::issue($user, 'mobile');
        $this->assertSame($this->issuedAt->copy()->addDays(7)->toIso8601String(), $pair['expires_at']);

        foreach ([24 * 3600, 24 * 3600 + 1, 7 * 86400 - 1] as $seconds) {
            $this->travelTo($this->issuedAt->copy()->addSeconds($seconds));
            $this->bearer($pair['access_token'])->assertOk()->assertJsonPath('user.id', $user->id);
        }
        $this->travelTo($this->issuedAt->copy()->addDays(7));
        $this->bearer($pair['access_token'])->assertUnauthorized();
        $this->travelTo($this->issuedAt->copy()->addDays(7)->addSecond());
        $this->bearer($pair['access_token'])->assertUnauthorized();
    }

    public static function mobileAccounts(): array
    {
        return [
            'passenger without roles' => ['passenger'],
            'passenger with bare User role' => ['generic_user'],
            'approved rider with bare User role' => ['rider'],
            'crew without staff capability' => ['crew'],
        ];
    }

    #[Test]
    #[DataProvider('staffSignals')]
    public function every_staff_signal_keeps_an_explicit_short_expiry(string $signal): void
    {
        $user = $this->mobileUser('generic_user');
        $this->grantStaff($user, $signal);
        $pair = TokenPair::issue($user->fresh(), 'staff');
        $this->assertSame($this->issuedAt->copy()->addDay()->toIso8601String(), $pair['expires_at']);
        $this->assertNotNull(PersonalAccessToken::findToken($pair['access_token'])->expires_at);

        $this->travelTo($this->issuedAt->copy()->addDay()->subSecond());
        $this->bearer($pair['access_token'])->assertOk()->assertJsonPath('user.id', $user->id);
        $this->travelTo($this->issuedAt->copy()->addDay());
        $this->bearer($pair['access_token'])->assertUnauthorized();
        $this->travelTo($this->issuedAt->copy()->addDays(7));
        $this->bearer($pair['access_token'])->assertUnauthorized();
    }

    #[Test]
    #[DataProvider('staffSignals')]
    public function current_staff_promotion_shortens_an_existing_week_token_on_the_next_request(string $signal): void
    {
        $user = $this->mobileUser('generic_user');
        $pair = TokenPair::issue($user, 'before-promotion');
        $this->travelTo($this->issuedAt->copy()->addHours(36));
        $this->bearer($pair['access_token'])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->grantStaff($user, $signal);
        $this->bearer($pair['access_token'])->assertUnauthorized();
        // This is an authentication decision against current privileges, not an expiry rewrite.
        $this->assertSame(
            $this->issuedAt->copy()->addDays(7)->toIso8601String(),
            PersonalAccessToken::findToken($pair['access_token'])->expires_at->toIso8601String()
        );
    }

    public static function staffSignals(): array
    {
        return [
            'admin type' => ['admin'],
            'superadmin type' => ['superadmin'],
            'other empty role' => ['role'],
            'direct permission' => ['permission'],
            'permission on generic User role' => ['user_role_permission'],
        ];
    }

    #[Test]
    public function removing_staff_capability_does_not_extend_an_already_short_token(): void
    {
        $user = $this->mobileUser('generic_user');
        $this->grantStaff($user, 'admin');
        $pair = TokenPair::issue($user->fresh(), 'staff');
        $user->forceFill(['type' => UserType::Passenger])->save();

        $this->travelTo($this->issuedAt->copy()->addDay()->addSecond());
        $this->bearer($pair['access_token'])->assertUnauthorized();
    }

    #[Test]
    public function a_configured_shorter_staff_limit_is_enforced_by_real_authentication(): void
    {
        config(['sanctum.short_expiration' => 60]);
        $staff = $this->mobileUser('generic_user');
        $this->grantStaff($staff, 'admin');
        $staffPair = TokenPair::issue($staff->fresh(), 'short-staff');
        $mobilePair = TokenPair::issue($this->mobileUser('generic_user'), 'mobile');

        $this->travelTo($this->issuedAt->copy()->addHour()->subSecond());
        $this->bearer($staffPair['access_token'])->assertOk();
        $this->travelTo($this->issuedAt->copy()->addHour());
        $this->bearer($staffPair['access_token'])->assertUnauthorized();
        $this->travelTo($this->issuedAt->copy()->addDay()->addSecond());
        $this->bearer($mobilePair['access_token'])->assertOk();
    }

    #[Test]
    public function an_earlier_explicit_expiry_on_a_marked_mobile_token_is_never_overridden(): void
    {
        $pair = TokenPair::issue($this->mobileUser('generic_user'), 'earlier-expiry');
        PersonalAccessToken::findToken($pair['access_token'])
            ->forceFill(['expires_at' => $this->issuedAt->copy()->addDays(2)])->save();
        $this->travelTo($this->issuedAt->copy()->addHours(36));
        $this->bearer($pair['access_token'])->assertOk();
        $this->travelTo($this->issuedAt->copy()->addDays(2)->addSecond());
        $this->bearer($pair['access_token'])->assertUnauthorized();
    }

    #[Test]
    #[DataProvider('loginMethods')]
    public function real_password_and_approved_otp_issuance_return_a_working_week_token(string $method): void
    {
        $user = $this->mobileUser('generic_user');
        $this->freshRequest();
        if ($method === 'password') {
            $response = $this->postJson(self::BASE.'/login', ['email' => $user->email, 'password' => 'password']);
            $prefix = '';
        } else {
            $user->forceFill(['phone' => '0798765432'])->save();
            $application = app(Applications::class)->firstOrCreate('testing', '0798765432');
            $application->forceFill([
                'status' => ApplicationStatus::Approved,
                'user_id' => $user->id,
                'rider_id' => $this->makeRider($user)->id,
                'decided_at' => now(),
            ])->save();
            BodaOtpChallenge::create([
                'brand' => 'testing', 'phone' => '254798765432',
                'code_hmac' => Hmac::otp('254798765432', '123456'),
                'expires_at' => now()->addMinutes(5), 'attempts' => 0,
            ]);
            $response = $this->postJson(self::BASE.'/boda/otp/verify', ['phone' => '0798765432', 'code' => '123456']);
            $prefix = 'session.';
        }

        $response->assertOk()->assertJsonPath($prefix.'user.id', $user->id)
            ->assertJsonPath($prefix.'token_type', 'bearer');
        $this->assertNotEmpty($response->json($prefix.'refresh_token'));
        $this->assertStringNotContainsString('expiry_policy', $response->getContent());
        $token = (string) $response->json($prefix.'access_token');
        $this->travelTo($this->issuedAt->copy()->addDay()->addSecond());
        $this->bearer($token)->assertOk()->assertJsonPath('user.id', $user->id);
        $this->travelTo($this->issuedAt->copy()->addDays(7));
        $this->bearer($token)->assertUnauthorized();
        Http::assertNothingSent();
    }

    public static function loginMethods(): array
    {
        return ['password' => ['password'], 'approved rider OTP' => ['otp']];
    }

    #[Test]
    public function a_long_token_cannot_bypass_a_configured_provider_mismatch(): void
    {
        $user = $this->mobileUser('generic_user');
        $pair = TokenPair::issue($user, 'provider');
        $this->travelTo($this->issuedAt->copy()->addHours(36));
        $this->bearer($pair['access_token'])->assertOk();
        config([
            'auth.guards.sanctum.provider' => 'incompatible',
            'auth.providers.incompatible' => ['driver' => 'eloquent', 'model' => Crew::class],
        ]);
        $this->bearer($pair['access_token'])->assertUnauthorized();
    }

    #[Test]
    #[DataProvider('unavailableAccounts')]
    public function a_long_token_does_not_restore_an_unavailable_account(string $change, int $status): void
    {
        $user = $this->mobileUser('generic_user');
        $pair = TokenPair::issue($user, 'unavailable');
        $this->travelTo($this->issuedAt->copy()->addHours(36));
        $this->bearer($pair['access_token'])->assertOk();
        match ($change) {
            'inactive' => $user->forceFill(['status' => false])->save(),
            'soft_deleted' => $user->delete(),
            'deleted' => $user->forceDelete(),
            'orphaned' => PersonalAccessToken::findToken($pair['access_token'])
                ->forceFill(['tokenable_id' => $user->id + 1_000_000])->save(),
        };
        $this->bearer($pair['access_token'])->assertStatus($status);
    }

    public static function unavailableAccounts(): array
    {
        return [
            'inactive' => ['inactive', 403],
            'soft deleted' => ['soft_deleted', 401],
            'deleted' => ['deleted', 401],
            'orphaned token' => ['orphaned', 401],
        ];
    }

    #[Test]
    public function a_refresh_credential_or_corrupted_bearer_never_authenticates(): void
    {
        $user = $this->mobileUser('generic_user');
        $pair = TokenPair::issue($user, 'bearer-only');
        foreach ([$pair['refresh_token'], $pair['access_token'].'corrupt', '999999|unknown'] as $invalid) {
            $this->bearer($invalid)->assertUnauthorized();
        }
        $this->bearer($pair['access_token'])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    #[Test]
    public function refresh_still_rescues_an_expired_week_token_with_the_same_payload_contract(): void
    {
        $user = $this->mobileUser('generic_user');
        $first = TokenPair::issue($user, 'refresh');
        $this->travelTo($this->issuedAt->copy()->addDays(7)->addSecond());
        $this->bearer($first['access_token'])->assertUnauthorized();

        $response = $this->refresh($first['refresh_token'])->assertOk();
        $this->assertSame([
            'user', 'crew', 'permissions', 'vehicle_users', 'termini', 'sacco',
            'access_token', 'token_type', 'refresh_token', 'expires_at', 'refresh_expires_at',
        ], array_keys($response->json()));
        $response->assertJsonPath('token_type', 'bearer')->assertJsonPath('user.id', $user->id);
        $this->assertStringNotContainsString('expiry_policy', $response->getContent());
        $this->assertNotSame($first['refresh_token'], $response->json('refresh_token'));
        $this->assertNotNull($this->refreshRow($first['refresh_token'])->revoked_at);
        $this->bearer((string) $response->json('access_token'))->assertOk()->assertJsonPath('user.id', $user->id);
    }

    #[Test]
    #[DataProvider('graceBoundaries')]
    public function lost_response_retry_preserves_the_existing_two_minute_grace(int $seconds, bool $allowed): void
    {
        $user = $this->mobileUser('generic_user');
        $first = TokenPair::issue($user, 'grace');
        $lost = $this->refresh($first['refresh_token'])->assertOk()->json();
        $this->travelTo($this->issuedAt->copy()->addSeconds($seconds));
        $response = $this->refresh($first['refresh_token']);
        if ($allowed) {
            $response->assertOk();
            $this->assertNotSame($lost['refresh_token'], $response->json('refresh_token'));
            $this->assertNotNull($this->refreshRow($lost['refresh_token'])->revoked_at);
            $this->bearer((string) $response->json('access_token'))->assertOk();
            $this->refresh((string) $response->json('refresh_token'))->assertOk();
        } else {
            $response->assertUnauthorized();
            $this->refresh($lost['refresh_token'])->assertUnauthorized();
        }
        // Existing parity: refresh-chain revocation does not revoke already issued access PATs.
        $this->bearer($lost['access_token'])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public static function graceBoundaries(): array
    {
        return ['exactly two minutes' => [120, true], 'past two minutes' => [121, false]];
    }

    #[Test]
    public function used_successor_replay_revokes_refresh_chains_but_preserves_existing_access_parity(): void
    {
        $user = $this->mobileUser('generic_user');
        $first = TokenPair::issue($user, 'replay');
        $other = TokenPair::issue($this->mobileUser('passenger'), 'other-user');
        $second = $this->refresh($first['refresh_token'])->assertOk()->json();
        $third = $this->refresh($second['refresh_token'])->assertOk()->json();

        $this->refresh($first['refresh_token'])->assertUnauthorized();
        $this->refresh($third['refresh_token'])->assertUnauthorized();
        $this->assertSame(0, RefreshToken::where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->bearer($third['access_token'])->assertOk()->assertJsonPath('user.id', $user->id);
        $this->refresh($other['refresh_token'])->assertOk();
    }

    #[Test]
    #[DataProvider('logoutScopes')]
    public function real_bearer_logout_preserves_access_refresh_and_push_scope(bool $all): void
    {
        $user = $this->mobileUser('generic_user');
        $phone = TokenPair::issue($user, 'phone');
        $tablet = TokenPair::issue($user, 'tablet');
        foreach (['phone', 'tablet'] as $device) {
            FirebaseToken::create(['user_id' => $user->id, 'device_id' => $device, 'firebase_token' => 'push-'.$device]);
        }
        $otherUser = $this->mobileUser('passenger');
        $other = TokenPair::issue($otherUser, 'other-user');

        $this->freshRequest();
        $this->withToken($phone['access_token'])->postJson(self::BASE.'/logout', ['all' => $all, 'device_id' => 'phone'])
            ->assertOk()->assertJsonPath('message', $all ? 'Signed out on every device' : 'Successfully logged out');
        $this->bearer($phone['access_token'])->assertUnauthorized();
        $this->bearer($tablet['access_token'])->assertStatus($all ? 401 : 200);
        $this->refresh($phone['refresh_token'])->assertUnauthorized();
        $this->refresh($tablet['refresh_token'])->assertUnauthorized();
        $this->assertSame($all ? [] : ['tablet'], FirebaseToken::where('user_id', $user->id)->pluck('device_id')->all());
        $this->bearer($other['access_token'])->assertOk()->assertJsonPath('user.id', $otherUser->id);
        $this->refresh($other['refresh_token'])->assertOk();
    }

    public static function logoutScopes(): array
    {
        return ['this device' => [false], 'all devices' => [true]];
    }

    private function mobileUser(string $kind): User
    {
        $user = $this->makePassenger();
        if (in_array($kind, ['generic_user', 'rider'], true)) {
            $user->assignRole(Role::findOrCreate('User', 'web'));
        }
        if ($kind === 'rider') {
            $this->makeRider($user);
        } elseif ($kind === 'crew') {
            $user->forceFill(['type' => UserType::Driver])->save();
        }

        return $user;
    }

    private function grantStaff(User $user, string $signal): void
    {
        match ($signal) {
            'admin' => $user->forceFill(['type' => UserType::Admin])->save(),
            'superadmin' => $user->forceFill(['type' => UserType::Superadmin])->save(),
            'role' => $user->assignRole(Role::findOrCreate('Sacco Admin', 'web')),
            'permission' => $user->givePermissionTo(Permission::findOrCreate('manage finance', 'web')),
            'user_role_permission' => Role::findOrCreate('User', 'web')->givePermissionTo(Permission::findOrCreate('manage finance', 'web')),
        };
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    private function freshRequest(): void
    {
        $this->app['session']->driver()->flush();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->flushHeaders();
    }

    private function bearer(string $token): TestResponse
    {
        $this->freshRequest();

        return $this->withToken($token)->postJson(self::BASE.'/user');
    }

    private function refresh(string $token): TestResponse
    {
        $this->freshRequest();

        return $this->postJson(self::BASE.'/refresh', ['refresh_token' => $token]);
    }

    private function refreshRow(string $plain): RefreshToken
    {
        return RefreshToken::where('token_hash', hash('sha256', $plain))->firstOrFail();
    }
}
