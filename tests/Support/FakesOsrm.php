<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

trait FakesOsrm
{
    private int $osrmConnectionAttempts = 0;

    /** @param callable|array<string, mixed>|null $callback */
    protected function fakeOsrm(callable|array|null $callback = null): void
    {
        $this->assertFalse($this->osrmRecording(), 'Register exactly one HTTP fake in each OSRM test.');
        Http::preventStrayRequests();
        Http::fake($callback);
    }

    protected function fakeOsrmRoute(float $km = 4.56789, int $engineSeconds = 9876, int $snapM = 5): void
    {
        $this->fakeOsrm(['*/route/v1/driving/*' => Http::response($this->osrmRouteBody($km, $engineSeconds, $snapM))]);
    }

    /** @return array<string, mixed> */
    protected function osrmRouteBody(float $km = 4.56789, int $engineSeconds = 9876, int $snapM = 5): array
    {
        $body = $this->osrmFixture('route_ok');
        $body['routes'][0]['distance'] = $km * 1000;
        $body['routes'][0]['duration'] = $engineSeconds;
        $body['waypoints'][0]['distance'] = $snapM;
        $body['waypoints'][1]['distance'] = $snapM;

        return $body;
    }

    /** @param  array<int, float|null>  $kilometres */
    protected function fakeOsrmTable(array $kilometres, array $snaps = [], int $destinationSnap = 2): void
    {
        $this->fakeOsrm(['*/table/v1/driving/*' => Http::response($this->osrmTableBody($kilometres, $snaps, $destinationSnap))]);
    }

    /**
     * @param  array<int, float|null>  $kilometres
     * @param  array<int, int>  $snaps
     * @return array<string, mixed>
     */
    protected function osrmTableBody(array $kilometres, array $snaps = [], int $destinationSnap = 2): array
    {
        $body = $this->osrmFixture('table_ok');
        $body['sources'] = [];
        $body['distances'] = [];
        $body['durations'] = [];
        $body['destinations'] = [['distance' => $destinationSnap, 'name' => '', 'location' => [36.825, -1.2864]]];
        foreach ($kilometres as $id => $km) {
            $body['sources'][] = ['distance' => $snaps[$id] ?? 3, 'name' => '', 'location' => [36.82, -1.28]];
            $body['distances'][] = [$km === null ? null : $km * 1000];
            $body['durations'][] = [$km === null ? null : (int) round($km / 22 * 3600)];
        }

        return $body;
    }

    protected function fakeOsrmDown(): void
    {
        $this->fakeOsrm(function () {
            $this->osrmConnectionAttempts++;

            return Http::failedConnection();
        });
    }

    protected function fakeOsrm5xx(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::response([], 503)]);
    }

    protected function fakeOsrmNoSegment(): void
    {
        $this->fakeOsrm(['*/v1/driving/*' => Http::response($this->osrmFixture('error_nosegment'), 400)]);
    }

    protected function assertNoOsrmCall(): void
    {
        $this->assertTrue($this->osrmRecording(), 'assertNoOsrmCall requires an active recording HTTP fake.');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/driving/'));
    }

    private function osrmRecording(): bool
    {
        return (bool) (new \ReflectionProperty(Http::getFacadeRoot(), 'recording'))->getValue(Http::getFacadeRoot());
    }

    /** @return array<string, mixed> */
    protected function osrmFixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/osrm/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
