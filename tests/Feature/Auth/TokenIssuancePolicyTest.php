<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Roles;
use App\Enums\UserType;
use App\Models\PersonalAccessToken;
use App\Models\RefreshToken;
use App\Services\Auth\AccessTokenLifetime;
use App\Services\Auth\TokenPair;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Queues\QueueTestCase;

final class TokenIssuancePolicyTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['sanctum.short_expiration' => 1440]);
        $this->travelTo(Carbon::parse('2026-12-05T12:00:00Z'));
    }

    #[Test]
    #[DataProvider('accountCapabilities')]
    public function issuance_uses_actual_capability_instead_of_the_bare_registration_role(
        UserType $type,
        array $roles,
        bool $directPermission,
        bool $passengerRolePermission,
        bool $short,
    ): void {
        $user = $this->makeUser($directPermission ? ['View Summaries'] : []);
        $user->forceFill(['type' => $type])->save();
        foreach ($roles as $name) {
            $role = Role::findOrCreate($name, 'web');
            if ($name === 'User' && $passengerRolePermission) {
                $role->givePermissionTo(Permission::findOrCreate('View Summaries', 'web'));
            }
            $user->assignRole($role);
        }

        $pair = TokenPair::issue($user->fresh(), 'test-policy');
        $pat = PersonalAccessToken::findToken($pair['access_token']);
        $expectedExpiry = now()->addMinutes($short ? 1440 : 10080);

        $this->assertNotNull($pat);
        $this->assertSame($expectedExpiry->toIso8601String(), $pair['expires_at']);
        $this->assertTrue($pat->expires_at->equalTo($expectedExpiry));
        $this->assertSame($short ? null : AccessTokenLifetime::MOBILE_POLICY, $pat->expiry_policy);
        $this->assertSame(['*'], $pat->abilities);
        $this->assertSame('test-policy', $pat->name);
        $this->assertSame($user->id, $pat->tokenable_id);
        $this->assertSame(['access_token', 'refresh_token', 'expires_at', 'refresh_expires_at'], array_keys($pair));
        $this->assertSame(now()->addDays(30)->toIso8601String(), $pair['refresh_expires_at']);
        $refresh = RefreshToken::where('token_hash', hash('sha256', $pair['refresh_token']))->sole();
        $this->assertTrue($refresh->expires_at->equalTo(now()->addDays(30)));
        $this->assertSame($user->id, $refresh->user_id);
    }

    public static function accountCapabilities(): array
    {
        return [
            'ordinary passenger' => [UserType::Passenger, [], false, false, false],
            'registered passenger or boda rider' => [UserType::Passenger, ['User'], false, false, false],
            'driver without privileged role keeps generic pair policy' => [UserType::Driver, [], false, false, false],
            'admin despite bare User' => [UserType::Admin, ['User'], false, false, true],
            'superadmin without roles' => [UserType::Superadmin, [], false, false, true],
            'direct permission' => [UserType::Passenger, ['User'], true, false, true],
            'User role with permissions' => [UserType::Passenger, ['User'], false, true, true],
            'additional staff role' => [UserType::Passenger, ['User', Roles::SACCO_ADMIN], false, false, true],
            'custom non-User role remains short' => [UserType::Passenger, ['Custom Reviewer'], false, false, true],
            'mobile stage manager' => [UserType::Passenger, [Roles::QUEUE_SUPERVISOR], false, false, true],
            'mobile investor' => [UserType::Passenger, [Roles::INVESTOR], false, false, true],
            'legacy Driver role is not widened' => [UserType::Driver, [Roles::DRIVER], false, false, true],
            'legacy Conductor role is not widened' => [UserType::Driver, [Roles::CONDUCTOR], false, false, true],
        ];
    }

    #[Test]
    public function a_shorter_configured_cap_is_written_to_staff_tokens_only(): void
    {
        config(['sanctum.short_expiration' => '60']);
        $staff = $this->makeUser(['View Summaries']);
        $passenger = $this->makeUser();

        $staffPair = TokenPair::issue($staff, 'staff');
        $passengerPair = TokenPair::issue($passenger, 'passenger');

        $this->assertSame(now()->addHour()->toIso8601String(), $staffPair['expires_at']);
        $this->assertTrue(PersonalAccessToken::findToken($staffPair['access_token'])->expires_at->equalTo(now()->addHour()));
        $this->assertSame(now()->addDays(7)->toIso8601String(), $passengerPair['expires_at']);
        $this->assertNull(PersonalAccessToken::findToken($staffPair['access_token'])->expiry_policy);
    }

    #[Test]
    public function issuing_a_long_token_does_not_mark_or_extend_existing_tokens(): void
    {
        $user = $this->makeUser();
        $legacyNull = $user->createToken('legacy-null')->accessToken;
        $legacyDated = $user->createToken('legacy-seven', ['*'], now()->addDays(7))->accessToken;
        $before = [$legacyNull->fresh()->getAttributes(), $legacyDated->fresh()->getAttributes()];

        TokenPair::issue($user, 'new-mobile');

        $this->assertSame($before, [$legacyNull->fresh()->getAttributes(), $legacyDated->fresh()->getAttributes()]);
        $this->assertNull($legacyNull->fresh()->expiry_policy);
        $this->assertNull($legacyDated->fresh()->expiry_policy);
    }

    #[Test]
    public function rotating_and_retrying_refresh_recheck_current_capability(): void
    {
        $user = $this->makeUser();
        $initial = TokenPair::issue($user, 'passenger');
        $rotated = TokenPair::rotate($initial['refresh_token']);
        $this->assertNotNull($rotated);
        $this->assertSame(AccessTokenLifetime::MOBILE_POLICY, PersonalAccessToken::findToken($rotated['tokens']['access_token'])->expiry_policy);

        $user->givePermissionTo(Permission::findOrCreate('View Summaries', 'web'));
        $retry = TokenPair::rotate($initial['refresh_token']);

        $this->assertNotNull($retry);
        $this->assertSame(now()->addDay()->toIso8601String(), $retry['tokens']['expires_at']);
        $this->assertNull(PersonalAccessToken::findToken($retry['tokens']['access_token'])->expiry_policy);
        $this->assertNotNull(RefreshToken::where('token_hash', hash('sha256', $rotated['tokens']['refresh_token']))->sole()->revoked_at);

        $next = TokenPair::rotate($retry['tokens']['refresh_token']);
        $this->assertNotNull($next);
        $this->assertSame(now()->addDay()->toIso8601String(), $next['tokens']['expires_at']);
        $this->assertNull(PersonalAccessToken::findToken($next['tokens']['access_token'])->expiry_policy);
    }
}
