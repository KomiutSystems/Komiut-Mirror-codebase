<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaRider;
use App\Services\Boda\Presence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTracingRedis;
use Tests\Feature\Queues\QueueTestCase;

/**
 * Presence benchmark, not a gate: BODA_BENCH=1 plus the Redis test env.
 * Seeds BODA_BENCH_RIDERS (2000) online riders around Nairobi, then times
 * pings and matches on each driver and prints p50/p95 in ms.
 */
final class PresenceBenchTest extends QueueTestCase
{
    use BodaFixtures;
    use UsesTracingRedis;

    protected function setUp(): void
    {
        if (getenv('BODA_BENCH') !== '1' || RedisPresenceTest::redisHost() === null) {
            $this->markTestSkipped('BODA_BENCH=1 and BODA_TEST_REDIS_HOST are needed.');
        }

        parent::setUp();
        RedisPresenceTest::useTestRedis($this);
        Redis::connection('boda')->flushdb();
    }

    #[Test]
    public function bench(): void
    {
        $n = (int) (getenv('BODA_BENCH_RIDERS') ?: 2000);
        $riders = $this->seedRiders($n);
        mt_srand(7);
        $presence = app(Presence::class);
        $rtt = $this->time(1000, fn () => Redis::connection('boda')->command('ping'));
        $pg = $this->time(1000, fn () => DB::select('select 1'));
        $report = [sprintf('riders=%d  round trip: redis p50 %.2f, postgres p50 %.2f', $n, $rtt[0], $pg[0])];

        foreach (['redis', 'database'] as $driver) {
            config(['boda.presence_driver' => $driver]);

            // Warm: a rider's position is in Redis and inside the persist interval.
            $ping = $this->time(1000, function () use ($presence, $riders): void {
                $r = $riders[mt_rand(0, count($riders) - 1)];
                $presence->report($r, -1.2864 + mt_rand(-900, 900) / 10000, 36.8250 + mt_rand(-900, 900) / 10000);
            });
            $match = $this->time(200, fn () => $presence->nearestAvailable('testing', RideClass::Boda, -1.2864 + mt_rand(-500, 500) / 10000, 36.8250 + mt_rand(-500, 500) / 10000, 5, 5));
            $report[] = sprintf('%-8s ping p50 %.2f p95 %.2f | match p50 %.2f p95 %.2f', $driver, ...$ping, ...$match);

            if ($driver === 'redis') {
                // Every ping past the interval also writes Postgres (1 in 12 at a 5 s ping).
                $this->travel(61)->seconds();
                $persist = $this->time(200, function () use ($presence, $riders): void {
                    $presence->report($riders[mt_rand(0, count($riders) - 1)], -1.2864, 36.8250);
                });
                $report[] = sprintf('redis    ping with Postgres persist p50 %.2f p95 %.2f', ...$persist);
                $this->travel(-61)->seconds();
            }
        }

        fwrite(STDERR, "\n".implode("\n", $report)."\n");
        $this->assertTrue(true);
    }

    #[Test]
    public function tracing_adds_at_most_point_three_ms_to_the_median_ping(): void
    {
        $this->useTracingRedis();
        $presence = app(Presence::class);
        $rider = $this->makeRider();
        $presence->goOnline($rider, $this->pickupLat, $this->pickupLng);
        $ping = fn () => $presence->report($rider, $this->pickupLat, $this->pickupLng, now(), 8.0, 0.0);

        config(['tracing.enabled' => true]);
        $on = $this->time(1000, $ping);
        $this->assertSame(1001, $this->traceRaw('LLEN', 'trace:buf:boda'));

        config(['tracing.enabled' => false]);
        $off = $this->time(1000, $ping);
        $this->assertSame(1001, $this->traceRaw('LLEN', 'trace:buf:boda'));
        $delta = [$on[0] - $off[0], $on[1] - $off[1]];
        fwrite(STDERR, sprintf(
            "\nTrace ping (%s), 1000 identical fixes: on p50 %.3f p95 %.3f ms; off p50 %.3f p95 %.3f ms; delta p50 %.3f p95 %.3f ms\n",
            config('database.redis.client'), ...$on, ...$off, ...$delta,
        ));
        $this->assertLessThanOrEqual(0.3, $delta[0], 'Trace push exceeds the 0.3 ms median ping budget.');
    }

    /** @return array{0: float, 1: float} p50, p95 in ms */
    private function time(int $times, \Closure $fn): array
    {
        $fn();   // connect outside the timing
        $ms = [];
        for ($i = 0; $i < $times; $i++) {
            $t = hrtime(true);
            $fn();
            $ms[] = (hrtime(true) - $t) / 1e6;
        }
        sort($ms);

        return [$ms[(int) floor(0.50 * ($times - 1))], $ms[(int) floor(0.95 * ($times - 1))]];
    }

    /** @return list<BodaRider> online through the Redis index (which also writes Postgres) */
    private function seedRiders(int $n): array
    {
        $password = Hash::make('x');
        $now = now();
        $base = $this->nextSequence() * 100000;
        foreach (array_chunk(range(1, $n), 500) as $chunk) {
            DB::table('users')->insert(array_map(fn (int $i): array => [
                'firstname' => 'Bench', 'lastname' => (string) $i, 'email' => 'bench'.($base + $i).'@example.test',
                'phone' => '2547'.str_pad((string) ($base + $i), 8, '0', STR_PAD_LEFT), 'password' => $password,
                'status' => true, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $userIds = DB::table('users')->where('firstname', 'Bench')->orderBy('id')->pluck('id')->all();

        foreach (array_chunk($userIds, 500) as $chunk) {
            DB::table('boda_riders')->insert(array_map(fn (int $uid): array => [
                'user_id' => $uid, 'brand' => 'testing', 'class' => 'boda', 'plate' => 'BN'.$uid, 'status' => 'approved',
                'approved_at' => $now, 'licence_verified_at' => $now, 'licence_expires_on' => $now->copy()->addYear()->toDateString(),
                'insurance_verified_at' => $now, 'insurance_expires_on' => $now->copy()->addYear()->toDateString(),
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        mt_srand(42);
        $presence = app(Presence::class);
        $riders = BodaRider::whereIn('user_id', $userIds)->get()->all();
        foreach ($riders as $r) {
            $presence->goOnline($r, -1.2864 + mt_rand(-900, 900) / 10000, 36.8250 + mt_rand(-900, 900) / 10000);
        }

        return $riders;
    }
}
