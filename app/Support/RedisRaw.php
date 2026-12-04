<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Redis;

final class RedisRaw
{
    public function command(string $connection, string|int|float ...$args): mixed
    {
        $args = array_map(fn ($arg): string => (string) $arg, $args);
        $client = Redis::connection($connection)->client();

        if ($client instanceof \Redis) {
            $client->clearLastError();
            $out = $client->rawCommand(...$args);
            if ($out === false && ($error = $client->getLastError()) !== null) {
                throw new \RuntimeException($error);
            }
        } else {
            $out = $client->executeRaw($args, $error);
            if ($error) {
                throw new \RuntimeException((string) $out);
            }
        }

        return self::nil($out);
    }

    /** @param list<string> $keys
     * @param  list<string|int|float>  $args
     */
    public function eval(string $connection, string $script, array $keys = [], array $args = []): mixed
    {
        return $this->command($connection, 'EVAL', $script, count($keys), ...$keys, ...$args);
    }

    private static function nil(mixed $value): mixed
    {
        if ($value === false) {
            return null;
        }

        return is_array($value) ? array_map(self::nil(...), $value) : $value;
    }
}
