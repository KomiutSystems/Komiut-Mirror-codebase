<?php

declare(strict_types=1);

namespace Tests\Unit\Routing;

use App\Services\Routing\Point;
use App\Services\Routing\Polyline;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PolylineTest extends TestCase
{
    #[Test]
    public function it_reads_and_writes_the_precision_five_reference_vector(): void
    {
        $encoded = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';
        $points = [new Point(38.5, -120.2), new Point(40.7, -120.95), new Point(43.252, -126.453)];

        $this->assertEquals($points, Polyline::decode($encoded));
        $this->assertSame($encoded, Polyline::encode($points));
        $this->assertSame([], Polyline::decode(''));
        $this->assertSame('', Polyline::encode([]));
    }

    #[Test]
    public function simplification_removes_jitter_but_preserves_turns_and_endpoints(): void
    {
        $points = [new Point(-1.28, 36.82), new Point(-1.27999, 36.821), new Point(-1.28, 36.822), new Point(-1.279, 36.822)];

        $this->assertSame([$points[0], $points[2], $points[3]], Polyline::simplify($points, 10));
        $this->assertSame([$points[0], $points[3]], Polyline::simplify($points, 500));
        $this->assertSame([], Polyline::simplify([]));
    }

    #[Test]
    public function distance_is_in_metres_and_clamps_to_segment_endpoints(): void
    {
        $line = [new Point(0, 36.8), new Point(0, 36.82)];

        $this->assertEqualsWithDelta(111.195, Polyline::distanceToLine(new Point(0.001, 36.81), $line), 0.01);
        $this->assertEqualsWithDelta(111.195, Polyline::distanceToLine(new Point(0, 36.821), $line), 0.01);
        $this->assertEqualsWithDelta(111.195, Polyline::distanceToLine(new Point(0.001, 36.8), [$line[0], $line[0]]), 0.01);
        $this->assertSame(INF, Polyline::distanceToLine($line[0], []));
    }

    #[Test]
    public function incomplete_coordinates_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Polyline::decode('_p~iF');
    }

    #[Test]
    public function invalid_encoded_bytes_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Polyline::decode('!');
    }
}
