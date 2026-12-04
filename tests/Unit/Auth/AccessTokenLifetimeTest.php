<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Services\Auth\AccessTokenLifetime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AccessTokenLifetimeTest extends TestCase
{
    #[Test]
    #[DataProvider('shortLifetimes')]
    public function short_lifetime_preserves_legacy_scalar_caps_with_a_finite_upper_bound(mixed $configured, int $expected): void
    {
        config(['sanctum.short_expiration' => $configured]);

        $this->assertSame($expected, AccessTokenLifetime::shortMinutes());
    }

    public static function shortLifetimes(): array
    {
        return [
            'one minute' => [1, 1],
            'shorter configured lifetime' => [90, 90],
            'environment string' => ['90', 90],
            'trimmed environment string' => [' 90 ', 90],
            'leading zeroes' => ['0090', 90],
            'signed positive string' => ['+60', 60],
            'one day' => [1440, 1440],
            'larger configuration is capped' => [10080, 1440],
            'oversized integer string' => ['999999999999999999999999999999', 1440],
            'missing configuration' => [null, 1440],
            'zero' => [0, 1440],
            'zero string' => ['0', 1440],
            'negative remains fail closed' => [-1, 0],
            'negative string remains fail closed' => ['-1', 0],
            'negative prefix remains fail closed' => ['-60 minutes', 0],
            'negative fraction remains fail closed' => [-1.5, 0],
            'empty string' => ['', 1440],
            'whitespace' => [' ', 1440],
            'boolean true preserves one minute' => [true, 1],
            'boolean false' => [false, 1440],
            'fraction truncates as before' => [1.5, 1],
            'fraction string truncates as before' => ['60.5', 60],
            'exponential string preserves cap' => ['1e2', 100],
            'infinity' => [INF, 1440],
            'not a number' => [NAN, 1440],
            'numeric prefix preserves cap' => ['90 minutes', 90],
            'nonnumeric string' => ['unusable', 1440],
            'array' => [[90], 1440],
        ];
    }
}
