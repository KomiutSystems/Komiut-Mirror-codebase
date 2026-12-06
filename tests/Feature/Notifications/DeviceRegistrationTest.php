<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\FirebaseToken;
use App\Models\User;
use App\Services\Notifications\DeviceRegistrations;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class DeviceRegistrationTest extends QueueTestCase
{
    use BodaFixtures;

    private const ENDPOINT = '/api/v1/auth/notifications/devices';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    #[Test]
    public function authentication_and_a_supported_role_are_required_before_device_mutation(): void
    {
        $this->postJson(self::ENDPOINT, ['token' => 'new', 'role' => 'rider'])->assertUnauthorized();
        $this->as($this->makePassenger());
        foreach (['admin', ['rider'], true] as $role) {
            $this->postJson(self::ENDPOINT, ['token' => 'new', 'role' => $role])->assertUnprocessable();
        }
        $this->assertSame(0, FirebaseToken::count());
    }

    #[Test]
    #[DataProvider('riderStates')]
    public function rider_role_uses_owned_profile_existence_not_readiness_or_brand(string $status, bool $expired): void
    {
        $rider = $this->makeRider(status: $status, attrs: [
            'brand' => 'other', 'licence_expires_on' => $expired ? now()->subDay() : now()->addYear(),
        ]);
        $this->as($rider->user);
        $this->postJson(self::ENDPOINT, [
            'token' => 'rider-install', 'role' => 'rider', 'locale' => 'sw', 'device_id' => 'phone',
            'user_id' => $this->makePassenger()->id, 'brand' => 'forged',
        ])->assertOk()->assertExactJson(['success' => true]);
        $this->assertDatabaseHas('firebase_tokens', [
            'firebase_token' => 'rider-install', 'user_id' => $rider->user_id,
            'role' => 'rider', 'brand' => 'testing', 'locale' => 'sw', 'device_id' => 'phone',
            'registration_key' => hash('sha256', 'rider-install'),
        ]);
        $this->assertFalse($rider->presence()->exists());
    }

    public static function riderStates(): array
    {
        return [
            'approved offline' => ['approved', false], 'expired documents' => ['approved', true],
            'pending' => ['pending', false], 'suspended' => ['suspended', false], 'rejected' => ['rejected', false],
        ];
    }

    #[Test]
    public function a_generic_user_role_does_not_authorize_rider_registration_or_change_a_previous_owner(): void
    {
        $previous = $this->device($this->makePassenger(), 'held');
        $before = $previous->getAttributes();
        $user = $this->makePassenger();
        $user->assignRole(Role::findOrCreate('User', 'web'));
        $this->as($user);
        $this->postJson(self::ENDPOINT, ['token' => 'held', 'role' => 'rider'])
            ->assertForbidden()->assertJsonPath('reason', 'not_a_rider');
        $this->assertSame($before, $previous->fresh()->getAttributes());
    }

    #[Test]
    public function a_claim_removes_duplicate_owners_and_former_owner_cleanup_cannot_delete_the_winner(): void
    {
        $first = $this->makePassenger();
        $second = $this->makePassenger();
        $this->device($first, 'shared');
        $this->device($first, 'shared');
        $this->device($second, 'shared', ['brand' => 'other']);
        $unrelated = $this->device($first, 'unrelated');
        $winner = $this->makePassenger();
        $this->as($winner);
        $this->postJson(self::ENDPOINT, ['token' => 'shared', 'role' => 'passenger', 'device_id' => 'phone'])
            ->assertOk();
        $row = FirebaseToken::where('firebase_token', 'shared')->sole();
        $this->assertSame($winner->id, (int) $row->user_id);
        $this->assertSame('passenger', $row->role);
        $this->assertSame(hash('sha256', 'shared'), $row->registration_key);

        $this->as($first);
        $this->deleteJson(self::ENDPOINT.'/shared')->assertOk()->assertExactJson(['success' => true]);
        $this->postJson('/api/v1/auth/logout', ['device_id' => 'phone'])->assertOk();
        $this->assertSame($winner->id, (int) $row->fresh()->user_id);
        $this->assertNotNull($unrelated->fresh());
    }

    #[Test]
    public function same_owner_omission_preserves_role_but_owner_or_brand_handoff_clears_it(): void
    {
        $rider = $this->makeRider();
        $devices = app(DeviceRegistrations::class);
        $row = $devices->register($rider->user, 'shared', ['role' => 'rider', 'locale' => 'sw', 'device_id' => 'old-phone']);
        $same = $devices->register($rider->user, 'shared');
        $this->assertSame($row->id, $same->id);
        $this->assertSame('rider', $same->role);
        $this->assertSame('sw', $same->locale);

        Context::add('brand', 'other');
        $moved = $devices->register($rider->user, 'shared');
        $this->assertNull($moved->role);
        $this->assertNull($moved->device_id);
        $devices->register($rider->user, 'shared', ['role' => 'rider', 'device_id' => 'rider-phone']);
        $newOwner = $devices->register($this->makePassenger(), 'shared');
        $this->assertNull($newOwner->role);
        $this->assertNull($newOwner->device_id);
        $this->assertSame('en', $newOwner->locale);
    }

    #[Test]
    public function explicit_role_changes_and_null_remain_idempotent_without_duplicate_rows(): void
    {
        $rider = $this->makeRider();
        $this->as($rider->user);
        foreach (['rider', 'passenger', null, 'rider'] as $role) {
            $this->postJson(self::ENDPOINT, ['token' => 'switch', 'role' => $role])->assertOk();
            $this->assertSame($role, FirebaseToken::where('firebase_token', 'switch')->sole()->role);
        }
        $this->assertSame(1, FirebaseToken::count());
    }

    #[Test]
    public function legacy_login_claims_the_exact_token_without_overwriting_another_device_or_inheriting_role(): void
    {
        $previous = $this->makeRider();
        app(DeviceRegistrations::class)->register($previous->user, 'shared', ['role' => 'rider']);
        $user = $this->makePassenger();
        $tablet = $this->device($user, 'tablet', ['device_id' => 'tablet', 'locale' => 'sw']);
        $this->freshRequest();
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'password',
            'firebase_token' => 'shared', 'device_id' => 'phone', 'role' => 'rider',
        ])->assertOk()->assertJsonPath('user.id', $user->id);
        $claimed = FirebaseToken::where('firebase_token', 'shared')->sole();
        $this->assertSame($user->id, (int) $claimed->user_id);
        $this->assertNull($claimed->role, 'Legacy login does not accept an unvalidated device role.');
        $this->assertSame('phone', $claimed->device_id);
        $this->assertSame('tablet', $tablet->fresh()->firebase_token);
        $this->assertSame('sw', $tablet->fresh()->locale);
    }

    #[Test]
    public function legacy_registration_also_uses_the_unique_claim_and_clears_the_old_role(): void
    {
        $rider = $this->makeRider();
        app(DeviceRegistrations::class)->register($rider->user, 'signup-device', ['role' => 'rider']);
        $this->freshRequest();
        $response = $this->postJson('/api/v1/auth/register', [
            'firstname' => 'New', 'lastname' => 'Passenger', 'email' => 'device-signup@example.test',
            'phone' => '0798765432', 'password' => 'password123', 'password_confirmation' => 'password123',
            'firebase_token' => 'signup-device', 'device_id' => 'signup-phone',
        ])->assertOk();
        $row = FirebaseToken::where('firebase_token', 'signup-device')->sole();
        $this->assertSame($response->json('user.id'), (int) $row->user_id);
        $this->assertNull($row->role);
        $this->assertSame(hash('sha256', 'signup-device'), $row->registration_key);
    }

    #[Test]
    public function claiming_a_legacy_install_preserves_its_existing_owner_locale_and_device_identifier(): void
    {
        $user = $this->makePassenger();
        $this->device($user, 'legacy', ['locale' => 'sw', 'device_id' => 'phone', 'platform' => 'ANDROID']);
        $row = app(DeviceRegistrations::class)->register($user, 'legacy');
        $this->assertSame('sw', $row->locale);
        $this->assertSame('phone', $row->device_id);
        $this->assertSame('ANDROID', $row->platform);
        $this->assertNull($row->role);
    }

    #[Test]
    public function identified_logout_and_unregister_remove_the_role_with_only_the_owned_device(): void
    {
        $rider = $this->makeRider();
        $devices = app(DeviceRegistrations::class);
        $this->as($rider->user);
        foreach (['phone', 'tablet'] as $id) {
            $this->postJson(self::ENDPOINT, ['token' => $id, 'device_id' => $id, 'role' => 'rider'])->assertOk();
        }
        $phone = FirebaseToken::where('firebase_token', 'phone')->sole();
        $this->postJson('/api/v1/auth/logout', ['device_id' => 'phone'])->assertOk();
        $this->assertNull($devices->currentForDelivery($phone->id, $rider->user_id, 'phone', 'rider'));
        $this->assertDatabaseHas('firebase_tokens', ['firebase_token' => 'tablet', 'role' => 'rider']);
        $this->as($rider->user);
        $this->deleteJson(self::ENDPOINT.'/tablet')->assertOk();
        $this->assertSame(0, FirebaseToken::count());
    }

    #[Test]
    public function unidentified_logout_preserves_existing_scope_and_all_logout_removes_all_owned_roles(): void
    {
        $rider = $this->makeRider();
        $devices = app(DeviceRegistrations::class);
        $devices->register($rider->user, 'phone', ['role' => 'rider']);
        $other = $devices->register($this->makePassenger(), 'other', ['role' => 'passenger']);
        $this->as($rider->user);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseHas('firebase_tokens', ['firebase_token' => 'phone', 'role' => 'rider']);
        $this->as($rider->user);
        $this->postJson('/api/v1/auth/logout', ['all' => true])->assertOk();
        $this->assertDatabaseMissing('firebase_tokens', ['firebase_token' => 'phone']);
        $this->assertNotNull($other->fresh());
    }

    #[Test]
    public function known_roles_separate_immediately_and_only_legacy_unknowns_follow_the_rollout_flag(): void
    {
        $rider = $this->makeRider();
        $devices = app(DeviceRegistrations::class);
        $riderDevice = $devices->register($rider->user, 'rider', ['role' => 'rider']);
        $devices->register($rider->user, 'passenger', ['role' => 'passenger']);
        $this->device($rider->user, 'legacy');
        $this->assertTrue(config('notifications.legacy_device_role_fallback', true));
        $this->assertEqualsCanonicalizing(['rider', 'legacy'], $devices->forRecipient($rider->user_id, 'rider')->pluck('firebase_token')->all());
        $this->assertEqualsCanonicalizing(['passenger', 'legacy'], $devices->forRecipient($rider->user_id, 'passenger')->pluck('firebase_token')->all());
        $this->assertNull($devices->currentForDelivery($riderDevice->id, $rider->user_id, 'rider', 'passenger'));
        config(['notifications.legacy_device_role_fallback' => false]);
        $this->assertSame(['rider'], $devices->forRecipient($rider->user_id, 'rider')->pluck('firebase_token')->all());
        $this->assertCount(3, $devices->forRecipient($rider->user_id));
    }

    #[Test]
    public function delivery_selects_the_latest_legacy_owner_until_a_new_claim(): void
    {
        $user = $this->makePassenger();
        $other = $this->makePassenger();
        $first = $this->device($user, 'ambiguous');
        $this->device($other, 'ambiguous', ['brand' => 'other']);
        $this->device($user, 'same-owner');
        $this->device($user, 'same-owner');
        $devices = app(DeviceRegistrations::class);
        $this->assertSame(['same-owner'], $devices->forRecipient($user->id, 'passenger')->pluck('firebase_token')->all());
        $this->assertNull($devices->currentForDelivery($first->id, $user->id, 'ambiguous', 'passenger'));
        $this->assertCount(1, $devices->forRecipient($user->id), 'Generic typed delivery also respects the latest owner.');
        $this->assertSame(['ambiguous'], $devices->forRecipient($other->id, 'passenger')->pluck('firebase_token')->all());
        $claimed = $devices->register($user, 'ambiguous', ['role' => 'passenger']);
        $this->assertNotNull($devices->currentForDelivery($claimed->id, $user->id, 'ambiguous', 'passenger'));
        $this->assertNull($devices->currentForDelivery($claimed->id, $other->id, 'ambiguous', 'passenger'));
        $this->assertNull($devices->currentForDelivery($claimed->id, $user->id, 'wrong-token', 'passenger'));
    }

    #[Test]
    public function delivery_rechecks_a_selected_rows_owner_role_and_deletion(): void
    {
        $rider = $this->makeRider();
        $devices = app(DeviceRegistrations::class);
        $selected = $devices->register($rider->user, 'selected', ['role' => 'rider']);
        $devices->register($rider->user, 'selected', ['role' => 'passenger']);
        $this->assertNull($devices->currentForDelivery($selected->id, $rider->user_id, 'selected', 'rider'));
        $newOwner = $this->makePassenger();
        $devices->register($newOwner, 'selected', ['role' => 'passenger']);
        $this->assertNull($devices->currentForDelivery($selected->id, $rider->user_id, 'selected', 'passenger'));
        FirebaseToken::whereKey($selected->id)->delete();
        $this->assertNull($devices->currentForDelivery($selected->id, $newOwner->id, 'selected', 'passenger'));
    }

    #[Test]
    public function schema_upgrade_preserves_legacy_duplicates_without_roles_and_rolls_back_only_new_metadata(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertGreaterThan(0, DB::transactionLevel());
        $migration = require database_path('migrations/2026_12_05_140000_add_registration_metadata_to_firebase_tokens.php');
        $migration->down();
        $this->device($this->makePassenger(), 'duplicate');
        $this->device($this->makePassenger(), 'duplicate');
        $before = DB::table('firebase_tokens')->orderBy('id')->get()->toArray();
        $migration->up();
        $migration->up();
        foreach (['role', 'registration_key'] as $name) {
            $column = collect(Schema::getColumns('firebase_tokens'))->firstWhere('name', $name);
            $this->assertTrue($column['nullable']);
            $this->assertNull($column['default']);
            $this->assertSame(0, DB::table('firebase_tokens')->whereNotNull($name)->count());
        }
        $this->assertTrue(collect(Schema::getIndexes('firebase_tokens'))->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['registration_key']));
        $migration->down();
        $this->assertEquals($before, DB::table('firebase_tokens')->orderBy('id')->get()->toArray());
        $migration->up();
    }

    private function device(User $user, string $token, array $attributes = []): FirebaseToken
    {
        $row = FirebaseToken::create(array_replace([
            'user_id' => $user->id, 'firebase_token' => $token, 'device_id' => null, 'brand' => 'testing',
        ], $attributes));
        if (array_key_exists('brand', $attributes)) {
            DB::table('firebase_tokens')->where('id', $row->id)->update(['brand' => $attributes['brand']]);
        }

        return $row->fresh();
    }

    private function freshRequest(): void
    {
        $this->app['session']->driver()->flush();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->flushHeaders();
    }

    private function as(User $user): void
    {
        $this->freshRequest();
        Sanctum::actingAs($user);
    }
}
