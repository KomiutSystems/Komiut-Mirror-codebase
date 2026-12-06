<?php

declare(strict_types=1);

namespace Tests\Feature\Tracing;

use App\Console\Commands\FlushTraces;
use App\Services\Tracing\TraceSink;
use App\Support\RedisRaw;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Tests\Concerns\UsesTracingRedis;
use Tests\TestCase;

final class FlushTracesTest extends TestCase
{
    use UsesTracingRedis;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tracing.enabled' => true, 'tracing.buffer_max' => 20000]);
        Storage::fake('traces');
        Log::spy();
    }

    #[Test]
    public function disabled_flushing_never_resolves_redis_or_writes_storage(): void
    {
        config(['tracing.enabled' => false]);
        $raw = Mockery::mock(new RedisRaw);
        $raw->shouldNotReceive('eval');
        $raw->shouldNotReceive('command');
        $this->app->instance(RedisRaw::class, $raw);

        $this->artisan('tracing:flush')->assertSuccessful();

        $this->assertSame([], Storage::disk('traces')->allFiles());
        Log::shouldNotHaveReceived('log');
    }

    #[Test]
    public function each_kind_is_one_private_gzip_with_nairobi_date_and_safe_summary(): void
    {
        $this->useFlushRedis();
        $matatu = $this->lines(1003);
        $this->seedBuffer('matatu', $matatu);
        app(TraceSink::class)->push('boda', ['i' => 9, 't' => 1796436000000, 'la' => -1.2864, 'lo' => 36.8250]);
        $boda = $this->bufferRaw('LRANGE', 'trace:buf:boda', 0, -1);
        $this->assertCount(1, $boda);
        $this->bufferRaw('SET', 'trace:dropped:matatu', 7, 'EX', 100);
        $this->assertNull($this->bufferRaw('GET', 'tracing-test-prefix:trace:dropped:matatu'));
        Carbon::setTestNow(Carbon::parse('2026-12-04T22:15:16Z'));
        try {
            $this->artisan('tracing:flush')->assertSuccessful();
        } finally {
            Carbon::setTestNow();
        }

        $disk = Storage::disk('traces');
        $this->assertCount(2, $disk->allFiles());
        foreach (['matatu' => $matatu, 'boda' => $boda] as $kind => $expected) {
            $files = $disk->allFiles('traces/'.$kind);
            $this->assertCount(1, $files);
            $this->assertMatchesRegularExpression('~^traces/'.$kind.'/dt=2026-12-05/011516-[A-Za-z0-9._-]+-[a-f0-9]{6}\.ndjson\.gz$~', $files[0]);
            $this->assertSame('private', config('filesystems.disks.traces.visibility'));
            if (PHP_OS_FAMILY !== 'Windows') {
                $this->assertSame('private', $disk->getVisibility($files[0]));
            }
            $gzip = $disk->get($files[0]);
            $this->assertSame(implode("\n", $expected)."\n", gzdecode($gzip));
            $this->assertSame([], $this->bufferRaw('LRANGE', 'trace:buf:'.$kind, 0, -1));
            $this->assertNull($this->bufferRaw('GET', 'trace:dropped:'.$kind));
            Log::shouldHaveReceived('log')->with('info', 'tracing.flushed', ['kind' => $kind, 'lines' => count($expected), 'bytes' => strlen($gzip), 'dropped' => $kind === 'matatu' ? 7 : 0])->once();
        }
    }

    #[Test]
    public function a_false_storage_result_restores_multiple_batches_in_order_and_stops_both_kinds(): void
    {
        $this->useFlushRedis();
        $before = $this->lines(2505);
        $this->seedBuffer('matatu', $before);
        $this->seedBuffer('boda', ['boda-pending']);
        $this->bufferRaw('SET', 'trace:dropped:matatu', 4, 'EX', 100);
        $this->failStorage(fn () => false);

        $this->artisan('tracing:flush')->assertFailed();

        $this->assertSame($before, $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
        $this->assertSame(['boda-pending'], $this->bufferRaw('LRANGE', 'trace:buf:boda', 0, -1));
        $this->assertSame('4', $this->bufferRaw('GET', 'trace:dropped:matatu'));
        $this->assertGreaterThan(172790, $this->bufferRaw('TTL', 'trace:buf:matatu'));
        $this->assertGreaterThan(172790, $this->bufferRaw('TTL', 'trace:dropped:matatu'));
        Log::shouldHaveReceived('log')->with('warning', 'tracing.flush_failed', ['kind' => 'matatu', 'error' => \RuntimeException::class])->once();
    }

    #[Test]
    public function restoration_keeps_the_newest_lines_and_counts_overflow_from_concurrent_pushes(): void
    {
        $this->useFlushRedis();
        config(['tracing.buffer_max' => 3000]);
        $before = $this->lines(2505);
        $concurrent = $this->lines(1500, 2506);
        $this->seedBuffer('matatu', $before);
        $this->bufferRaw('SET', 'trace:dropped:matatu', 2, 'EX', 100);
        $this->failStorage(function () use ($concurrent): never {
            $this->seedBuffer('matatu', $concurrent);
            throw new \RuntimeException('synthetic private GPS must not enter logs');
        });

        $this->artisan('tracing:flush')->assertFailed();

        $this->assertSame(array_slice([...$before, ...$concurrent], -3000), $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
        $this->assertSame('1007', $this->bufferRaw('GET', 'trace:dropped:matatu'));
        $this->assertGreaterThan(172790, $this->bufferRaw('TTL', 'trace:buf:matatu'));
        $this->assertGreaterThan(172790, $this->bufferRaw('TTL', 'trace:dropped:matatu'));
        Log::shouldHaveReceived('log')->with('warning', 'tracing.flush_failed', ['kind' => 'matatu', 'error' => \RuntimeException::class])->once();
    }

    #[Test]
    public function a_later_drain_failure_restores_only_known_lines_before_the_remaining_buffer(): void
    {
        $this->useFlushRedis();
        $before = $this->lines(2505);
        $this->seedBuffer('matatu', $before);
        $calls = 0;
        $this->interceptEval(function (RedisRaw $real, string $connection, string $script, array $keys, array $args) use (&$calls): mixed {
            if (str_contains($script, "'LRANGE'") && ++$calls === 2) {
                throw new \RuntimeException('synthetic private GPS must not enter logs');
            }

            return $real->eval($connection, $script, $keys, $args);
        });

        $this->artisan('tracing:flush')->assertFailed();

        $this->assertSame($before, $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
        $this->assertSame([], Storage::disk('traces')->allFiles());
    }

    #[Test]
    public function compression_failure_restores_the_original_order(): void
    {
        $this->useFlushRedis();
        $before = $this->lines(1003);
        $this->seedBuffer('matatu', $before);
        $command = new class extends FlushTraces
        {
            protected function compress(string $lines): string
            {
                throw new \RuntimeException('synthetic private GPS must not enter logs');
            }
        };

        $this->assertSame(Command::FAILURE, $command->handle());

        $this->assertSame($before, $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
        $this->assertSame([], Storage::disk('traces')->allFiles());
    }

    #[Test]
    public function counter_failure_after_upload_does_not_requeue_durable_lines_or_clear_unread_drops(): void
    {
        $this->useFlushRedis();
        $before = $this->lines(3);
        $this->seedBuffer('matatu', $before);
        $this->seedBuffer('boda', ['boda-pending']);
        $this->bufferRaw('SET', 'trace:dropped:matatu', 7, 'EX', 100);
        $this->interceptEval(function (RedisRaw $real, string $connection, string $script, array $keys, array $args): mixed {
            if (str_contains($script, "'DEL'")) {
                throw new \RuntimeException('counter unavailable');
            }

            return $real->eval($connection, $script, $keys, $args);
        });

        $this->artisan('tracing:flush')->assertFailed();

        $files = Storage::disk('traces')->allFiles();
        $this->assertCount(1, $files);
        $this->assertSame(implode("\n", $before)."\n", gzdecode(Storage::disk('traces')->get($files[0])));
        $this->assertSame([], $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
        $this->assertSame('7', $this->bufferRaw('GET', 'trace:dropped:matatu'));
        $this->assertSame(['boda-pending'], $this->bufferRaw('LRANGE', 'trace:buf:boda', 0, -1));
    }

    #[Test]
    public function logging_failure_cannot_requeue_uploaded_lines_or_fail_the_run(): void
    {
        $this->useFlushRedis();
        $this->seedBuffer('matatu', $this->lines(2));
        $previous = Log::getFacadeRoot();
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('log')->once()->andThrow(new \RuntimeException('logger down'));
        Log::swap($logger);

        try {
            $status = app(FlushTraces::class)->handle();
        } finally {
            Log::swap($previous);
        }
        $this->assertSame(Command::SUCCESS, $status);

        $this->assertCount(1, Storage::disk('traces')->allFiles());
        $this->assertSame([], $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
    }

    #[Test]
    public function restoration_and_logging_failures_are_contained_without_the_original_exception(): void
    {
        $this->useFlushRedis();
        $this->seedBuffer('matatu', $this->lines(2));
        $this->seedBuffer('boda', ['boda-pending']);
        $this->failStorage(fn () => false);
        $this->interceptEval(function (RedisRaw $real, string $connection, string $script, array $keys, array $args): mixed {
            if (str_contains($script, "'LPUSH'")) {
                throw new \RuntimeException('synthetic private GPS must not enter logs');
            }

            return $real->eval($connection, $script, $keys, $args);
        });
        $previous = Log::getFacadeRoot();
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('log')->twice()->andThrow(new \RuntimeException('logger down'));
        Log::swap($logger);

        try {
            $status = app(FlushTraces::class)->handle();
        } finally {
            Log::swap($previous);
        }
        $this->assertSame(Command::FAILURE, $status);

        $this->assertSame(['boda-pending'], $this->bufferRaw('LRANGE', 'trace:buf:boda', 0, -1));
    }

    #[Test]
    public function a_run_drains_at_most_fifty_thousand_lines_per_kind(): void
    {
        $this->useFlushRedis();
        config(['tracing.buffer_max' => 60000]);
        $before = $this->lines(50007);
        $this->seedBuffer('matatu', $before);
        $this->seedBuffer('boda', ['boda-pending']);

        $this->artisan('tracing:flush')->assertSuccessful();

        $disk = Storage::disk('traces');
        $this->assertCount(2, $disk->allFiles());
        $files = $disk->allFiles('traces/matatu');
        $this->assertCount(1, $files);
        $this->assertSame(implode("\n", array_slice($before, 0, 50000))."\n", gzdecode($disk->get($files[0])));
        $this->assertSame(array_slice($before, 50000), $this->bufferRaw('LRANGE', 'trace:buf:matatu', 0, -1));
        $this->assertSame([], $this->bufferRaw('LRANGE', 'trace:buf:boda', 0, -1));
    }

    #[Test]
    public function an_empty_buffer_does_not_create_an_object_or_acknowledge_old_drops(): void
    {
        $this->useFlushRedis();
        $this->bufferRaw('SET', 'trace:dropped:matatu', 7, 'EX', 100);

        $this->artisan('tracing:flush')->assertSuccessful();

        $this->assertSame([], Storage::disk('traces')->allFiles());
        $this->assertSame('7', $this->bufferRaw('GET', 'trace:dropped:matatu'));
        Log::shouldNotHaveReceived('log');
    }

    #[Test]
    public function the_schedule_runs_each_minute_on_one_server_without_overlap_only_when_enabled(): void
    {
        $this->app->make(Kernel::class);
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'tracing:flush'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        config(['tracing.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    #[Test]
    public function both_traces_disk_modes_are_private_and_throw_on_write_errors(): void
    {
        $key = 'TRACES_DISK';
        $original = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        try {
            foreach (['local', 's3'] as $driver) {
                putenv($key.'='.$driver);
                $_ENV[$key] = $_SERVER[$key] = $driver;
                $disk = (require base_path('config/filesystems.php'))['disks']['traces'];
                $this->assertSame($driver, $disk['driver']);
                $this->assertSame('private', $disk['visibility']);
                $this->assertTrue($disk['throw']);
                if ($driver === 'local') {
                    $this->assertSame(storage_path('app/private/traces'), $disk['root']);
                    $this->assertFalse($disk['serve']);
                } else {
                    $this->assertSame('eu-central-1', $disk['region']);
                }
            }
        } finally {
            $original[0] === false ? putenv($key) : putenv($key.'='.$original[0]);
            if ($original[1] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $original[1];
            }
            if ($original[2] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $original[2];
            }
        }
    }

    /** @return list<string> */
    private function lines(int $count, int $start = 1): array
    {
        return array_map(fn (int $id): string => json_encode(['i' => $id, 't' => 1796436000000, 'la' => -1.2864, 'lo' => 36.8250], JSON_THROW_ON_ERROR), range($start, $start + $count - 1));
    }

    private function useFlushRedis(): void
    {
        $this->useTracingRedis();
        // Bulk fixture setup/inspection is not the bounded production connection.
        config(['database.redis.boda.timeout' => 1.0, 'database.redis.boda.read_timeout' => 2.0, 'database.redis.boda.read_write_timeout' => 2.0]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        foreach (['timeout', 'read_timeout', 'read_write_timeout'] as $key) {
            $this->assertSame(0.05, config('database.redis.boda_fast.'.$key));
        }
    }

    private function bufferRaw(string|int|float ...$args): mixed
    {
        return (new RedisRaw)->command('boda', ...$args);
    }

    /** @param list<string> $lines */
    private function seedBuffer(string $kind, array $lines): void
    {
        foreach (array_chunk($lines, 1000) as $batch) {
            $this->bufferRaw('RPUSH', 'trace:buf:'.$kind, ...$batch);
        }
    }

    private function failStorage(callable $write): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andReturnUsing($write);
        Storage::shouldReceive('disk')->with('traces')->andReturn($disk);
    }

    private function interceptEval(callable $intercept): void
    {
        $real = new RedisRaw;
        $proxy = Mockery::mock($real);
        $proxy->shouldReceive('eval')->andReturnUsing(fn (string $connection, string $script, array $keys = [], array $args = []) => $intercept($real, $connection, $script, $keys, $args));
        $this->app->instance(RedisRaw::class, $proxy);
    }
}
