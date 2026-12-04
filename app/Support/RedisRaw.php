<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Redis;
use Predis\Connection\ConnectionException;

final class RedisRaw
{
    public function command(string $connection, string|int|float ...$args): mixed
    {
        $args = array_map(fn ($arg): string => (string) $arg, $args);
        try {
            $client = Redis::connection($connection)->client();
            if ($client instanceof \Redis) {
                $client->clearLastError();
                try {
                    $out = $client->rawCommand(...$args);
                } catch (\RedisException $error) {
                    if (preg_match('/^(ERR|WRONGTYPE|NOAUTH|NOPERM|READONLY|NOSCRIPT|BUSY|LOADING|EXECABORT|OOM|MISCONF|CROSSSLOT|MOVED|ASK)\\b/', $error->getMessage())) {
                        throw new RedisCommandError($error->getMessage(), 0, $error);
                    }
                    throw $error;
                }
                if ($out === false && ($error = $client->getLastError()) !== null) {
                    throw new RedisCommandError($error);
                }
            } else {
                $out = $client->executeRaw($args, $error);
                if ($error) {
                    throw new RedisCommandError((string) $out);
                }
            }
        } catch (\RedisException|ConnectionException|RedisCommandError $error) {
            if (preg_match('/went away|socket|read error on connection|Error while reading|Error while writing|Connection closed|READONLY|Connection lost|Connection refused|timed out/i', $error->getMessage())) {
                Redis::purge($connection);
            }
            throw $error;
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
