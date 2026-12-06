<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\FirebaseToken;
use App\Models\User;
use App\Services\Notifications\DeviceRegistrations;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Boda\BodaFixtures;
use Tests\Feature\Queues\QueueTestCase;

final class DeviceRegistrationReviewTest extends QueueTestCase
{
    use BodaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function device(User $user, string $token, array $attributes = []): FirebaseToken
    {
        $id = DB::table('firebase_tokens')->insertGetId(array_replace([
            'user_id' => $user->id, 'firebase_token' => $token, 'brand' => 'testing',
            'role' => null, 'registration_key' => null, 'locale' => null,
            'platform' => null, 'device_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ], $attributes));

        return FirebaseToken::findOrFail($id);
    }

    #[Test]
    #[DataProvider('audiencesAndFormats')]
    public function the_newest_updated_owner_receives_a_shared_token_in_every_format_and_audience(?string $audience, bool $modern): void
    {
        config(['notifications.boda_push_v2' => $modern]);
        $newOwner = $this->makePassenger();
        $oldOwner = $this->makePassenger();
        $newer = $this->device($newOwner, 'shared-token', ['role' => $audience, 'updated_at' => now()]);
        $older = $this->device($oldOwner, 'shared-token', ['role' => $audience, 'updated_at' => now()->subMinute()]);
        $devices = app(DeviceRegistrations::class);

        $this->assertGreaterThan($newer->id, $older->id, 'Timestamp priority must beat a higher row id.');
        $this->assertSame([$newer->id], $devices->forRecipient($newOwner->id, $audience)->modelKeys());
        $this->assertSame([], $devices->forRecipient($oldOwner->id, $audience)->modelKeys());
        $this->assertNull($devices->currentForDelivery($older->id, $oldOwner->id, 'shared-token', $audience));
        $this->assertSame($newer->id, $devices->currentForDelivery($older->id, $newOwner->id, 'shared-token', $audience)->id);
        $this->assertSame(2, FirebaseToken::where('firebase_token', 'shared-token')->count(), 'Selection must not rewrite legacy data.');
    }

    public static function audiencesAndFormats(): array
    {
        $cases = [];
        foreach ([null, 'passenger', 'rider'] as $audience) {
            foreach ([false, true] as $modern) {
                $cases[($audience ?? 'generic').($modern ? ' modern' : ' legacy')] = [$audience, $modern];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('timestampTies')]
    public function timestamp_ties_use_the_greatest_id_and_null_timestamps_are_oldest(?int $firstAge, ?int $secondAge, int $winner): void
    {
        $one = $this->makePassenger();
        $two = $this->makePassenger();
        $first = $this->device($one, 'tie', ['updated_at' => $firstAge === null ? null : now()->subSeconds($firstAge)]);
        $second = $this->device($two, 'tie', ['updated_at' => $secondAge === null ? null : now()->subSeconds($secondAge)]);
        $devices = app(DeviceRegistrations::class);

        $this->assertSame($winner === 1 ? [$first->id] : [], $devices->forRecipient($one->id, 'rider')->modelKeys());
        $this->assertSame($winner === 2 ? [$second->id] : [], $devices->forRecipient($two->id, 'rider')->modelKeys());
    }

    public static function timestampTies(): array
    {
        return ['same timestamp' => [0, 0, 2], 'both null' => [null, null, 2], 'newer id with null loses' => [10, null, 1], 'nonnull beats null' => [null, 10, 2]];
    }

    #[Test]
    #[DataProvider('ownerChanges')]
    public function the_latest_registration_wins_before_role_filtering(bool $sameOwner): void
    {
        $oldOwner = $this->makePassenger();
        $newOwner = $sameOwner ? $oldOwner : $this->makePassenger();
        $this->device($oldOwner, 'role-switch', ['role' => 'rider', 'updated_at' => now()->subMinute()]);
        $latest = $this->device($newOwner, 'role-switch', ['role' => 'passenger']);
        $devices = app(DeviceRegistrations::class);

        $this->assertCount(0, $devices->forRecipient($oldOwner->id, 'rider'));
        $this->assertCount(0, $devices->forRecipient($newOwner->id, 'rider'));
        $this->assertSame([$latest->id], $devices->forRecipient($newOwner->id, 'passenger')->modelKeys());
        DB::table('firebase_tokens')->where('id', $latest->id)->update(['role' => null]);
        config(['notifications.legacy_device_role_fallback' => false]);
        $this->assertCount(0, $devices->forRecipient($oldOwner->id, 'rider'));
        $this->assertCount(0, $devices->forRecipient($newOwner->id, 'rider'));
        config(['notifications.legacy_device_role_fallback' => true]);
        $this->assertSame([$latest->id], $devices->forRecipient($newOwner->id, 'rider')->modelKeys());
    }

    public static function ownerChanges(): array
    {
        return ['same owner role switch' => [true], 'new owner role switch' => [false]];
    }

    #[Test]
    public function first_claim_preserves_swahili_from_an_owned_null_brand_legacy_row(): void
    {
        $user = $this->makePassenger();
        $legacy = $this->device($user, 'swahili', ['brand' => null, 'locale' => 'sw', 'platform' => 'ANDROID', 'device_id' => 'phone']);

        $claimed = app(DeviceRegistrations::class)->register($user, 'swahili');

        $this->assertNotSame($legacy->id, $claimed->id);
        $this->assertSame(['sw', 'ANDROID', 'phone', 'testing'], [$claimed->locale, $claimed->platform, $claimed->device_id, $claimed->brand]);
        $this->assertSame(1, FirebaseToken::where('firebase_token', 'swahili')->count());
    }

    #[Test]
    public function legacy_metadata_prefers_exact_brand_before_recency_and_never_copies_another_owner(): void
    {
        $user = $this->makePassenger();
        $this->device($user, 'preference', ['brand' => null, 'locale' => 'sw', 'device_id' => 'null-brand', 'updated_at' => now()]);
        $this->device($user, 'preference', ['brand' => 'testing', 'locale' => 'en', 'device_id' => 'exact-brand', 'updated_at' => now()->subMinute()]);
        $this->device($this->makePassenger(), 'preference', ['brand' => 'testing', 'locale' => 'sw', 'device_id' => 'other-owner']);
        $claimed = app(DeviceRegistrations::class)->register($user, 'preference');
        $this->assertSame(['en', 'exact-brand'], [$claimed->locale, $claimed->device_id]);

        $this->device($this->makePassenger(), 'foreign-only', ['brand' => null, 'locale' => 'sw', 'device_id' => 'private-device']);
        $foreign = app(DeviceRegistrations::class)->register($user, 'foreign-only');
        $this->assertSame('en', $foreign->locale);
        $this->assertNull($foreign->device_id);
    }

    #[Test]
    public function a_queued_install_survives_its_first_claim_but_not_role_or_owner_handoff(): void
    {
        $rider = $this->makeRider();
        $legacy = $this->device($rider->user, 'queued', ['brand' => null, 'locale' => 'sw']);
        $devices = app(DeviceRegistrations::class);
        $claimed = $devices->register($rider->user, 'queued', ['role' => 'rider']);
        $this->assertNull($legacy->fresh());
        $current = $devices->currentForDelivery($legacy->id, $rider->user_id, 'queued', 'rider');
        $this->assertSame([$claimed->id, 'sw', 'rider', 'testing'], [$current->id, $current->locale, $current->role, $current->brand]);
        $this->assertNull($devices->currentForDelivery($legacy->id, $rider->user_id, 'wrong-token', 'rider'));
        $devices->register($rider->user, 'queued', ['role' => 'passenger']);
        $this->assertNull($devices->currentForDelivery($legacy->id, $rider->user_id, 'queued', 'rider'));
        Context::add('brand', 'other');
        $moved = $devices->register($rider->user, 'queued', ['role' => 'rider']);
        $this->assertSame('other', $devices->currentForDelivery($legacy->id, $rider->user_id, 'queued', 'rider')->brand);
        $devices->register($this->makePassenger(), 'queued', ['role' => 'passenger']);
        $this->assertNull($devices->currentForDelivery($legacy->id, $rider->user_id, 'queued', 'rider'));
        $this->assertNotNull($moved->fresh());
    }

    #[Test]
    public function suppression_diagnostics_contain_only_an_aggregate_count(): void
    {
        $old = $this->makePassenger();
        $new = $this->makePassenger();
        $row = $this->device($old, 'private-raw-token', ['updated_at' => now()->subMinute()]);
        $this->device($new, 'private-raw-token');
        Log::spy();

        $this->assertCount(0, app(DeviceRegistrations::class)->forRecipient($old->id, 'rider'));
        $this->assertNull(app(DeviceRegistrations::class)->currentForDelivery($row->id, $old->id, 'private-raw-token', 'rider'));

        Log::shouldHaveReceived('info')->with('push: devices suppressed', ['count' => 1])->twice();
    }

    #[Test]
    public function a_delivery_read_overlapping_first_registration_resolves_the_committed_install_after_replacement(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $database = config('database.connections.pgsql');
        $database['url'] = null;
        config(['database.connections.device_review_fixture' => $database]);
        $fixture = DB::connection('device_review_fixture');
        $this->assertSame(0, $fixture->transactionLevel());
        $nonce = bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir().'/device-review-'.$nonce;
        mkdir($directory, 0700, true);
        $genderId = $fixture->table('genders')->insertGetId(['name' => $nonce, 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
        $userId = $fixture->table('users')->insertGetId([
            'firstname' => 'Device', 'lastname' => 'Review', 'email' => $nonce.'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused',
            'dob' => '1990-01-01', 'gender_id' => $genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = 'concurrent-'.$nonce;
        $oldId = $fixture->table('firebase_tokens')->insertGetId([
            'user_id' => $userId, 'firebase_token' => $token, 'locale' => 'sw', 'brand' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/notifications/device_registration_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'], 'DB_USERNAME' => (string) $database['username'], 'DB_PASSWORD' => (string) $database['password'],
        ], json_encode([
            'config' => ['app.env' => 'testing', 'app.key' => config('app.key'), 'database.default' => 'pgsql', 'database.connections.pgsql' => $database, 'cache.default' => 'array'],
            'directory' => $directory, 'user_id' => $userId, 'token' => $token, 'worker' => 'register',
            'attributes' => ['role' => 'passenger'], 'hold' => true, 'action' => 'register', 'hold_at' => 'upsert',
        ], JSON_THROW_ON_ERROR), 30);
        try {
            $worker->start();
            $until = microtime(true) + 12;
            while (! is_file($directory.'/register.locked') && microtime(true) < $until) {
                $this->assertTrue($worker->isRunning(), $worker->getErrorOutput());
                usleep(10000);
                clearstatcache();
            }
            $this->assertFileExists($directory.'/register.locked');
            $this->assertNotSame((int) DB::selectOne('select pg_backend_pid() as pid')->pid, (int) file_get_contents($directory.'/register.locked'));
            $devices = app(DeviceRegistrations::class);
            $this->assertSame($oldId, $devices->currentForDelivery($oldId, $userId, $token, 'passenger')->id);
            touch($directory.'/register.release');
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(0, $result['transaction_level_at_entry']);
            $this->assertNotSame($oldId, $result['id']);
            $current = $devices->currentForDelivery($oldId, $userId, $token, 'passenger');
            $this->assertSame($result['id'], $current->id);
            $this->assertSame('sw', $current->locale);
            $this->assertSame('passenger', $current->role);
            $this->assertSame(1, $fixture->table('firebase_tokens')->where('firebase_token', $token)->count());
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
            $fixture->table('firebase_tokens')->where('user_id', $userId)->delete();
            $fixture->table('users')->where('id', $userId)->delete();
            $fixture->table('genders')->where('id', $genderId)->delete();
            DB::purge('device_review_fixture');
            $this->app['files']->deleteDirectory($directory);
        }
    }
}
