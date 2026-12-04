<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class BodaConfigTest extends TestCase
{
    /** @return array<string, array{0: string, 1: float, 2: int}> */
    public static function overrides(): array
    {
        return [
            'empty' => ['', 1.0, 1],
            'zero' => ['0', 1.0, 1],
            'negative' => ['-10', 1.0, 1],
            'positive' => ['2.5', 2.5, 2],
        ];
    }

    #[Test]
    #[DataProvider('overrides')]
    public function routing_related_env_overrides_cannot_disable_quotes_or_dispatch(string $override, float $floatValue, int $intValue): void
    {
        $keys = ['BODA_AVG_KMH', 'BODA_ROAD_FACTOR', 'BODA_MAX_CANDIDATES', 'BODA_FARE_RATIO_CAP'];
        $original = [];
        foreach ($keys as $key) {
            $original[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key.'='.$override);
            $_ENV[$key] = $_SERVER[$key] = $override;
        }

        try {
            $config = require base_path('config/boda.php');
            $this->assertSame($floatValue, $config['avg_kmh']);
            $this->assertSame($floatValue, $config['road_factor']);
            $this->assertSame($floatValue, $config['fare_ratio_cap']);
            $this->assertSame($intValue, $config['max_candidates']);
        } finally {
            foreach ($original as $key => [$process, $env, $server]) {
                putenv($process === false ? $key : $key.'='.$process);
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }
}
