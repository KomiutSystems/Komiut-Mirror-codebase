<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Support\RedisRaw;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

trait UsesTracingRedis
{
    protected function useTracingRedis(): void
    {
        $host = getenv('BODA_TEST_REDIS_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('BODA_TEST_REDIS_HOST is not set.');
        }

        $connection = array_replace(config('database.redis.boda_fast'), [
            'url' => null,
            'host' => $host,
            'port' => (int) (getenv('BODA_TEST_REDIS_PORT') ?: 6379),
            'database' => (int) (getenv('BODA_TEST_REDIS_DB') ?: 12),
            'username' => null,
            'password' => null,
            'prefix' => 'tracing-test-prefix:',
        ]);
        config([
            'database.redis.client' => getenv('REDIS_CLIENT') ?: (extension_loaded('redis') ? 'phpredis' : 'predis'),
            'database.redis.boda_fast' => $connection,
            'database.redis.boda' => array_replace($connection, ['prefix' => '']),
            'tracing.enabled' => true,
            'tracing.buffer_max' => 20000,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $this->traceRaw('FLUSHDB');
        $this->useTracingFileCache();
    }

    protected function traceRaw(string|int|float ...$args): mixed
    {
        return (new RedisRaw)->command('boda_fast', ...$args);
    }

    protected function useTracingFileCache(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tracing-test-'.bin2hex(random_bytes(8));
        config(['cache.stores.file.path' => $directory, 'cache.stores.file.lock_path' => $directory]);
        Cache::purge('file');
        $store = Cache::store('file');
        $this->beforeApplicationDestroyed(function () use ($store, $directory): void {
            $store->flush();
            if (is_dir($directory)) {
                rmdir($directory);
            }
        });
    }
}
