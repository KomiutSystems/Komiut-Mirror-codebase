<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

trait FakesOsrm
{
    protected function fakeOsrmRoute(float $km = 4.56789, int $engineSeconds = 9876, int $snapM = 5): void
    {
        Http::preventStrayRequests();
        $body = $this->osrmFixture('route_ok');
        $body['routes'][0]['distance'] = $km * 1000;
        $body['routes'][0]['duration'] = $engineSeconds;
        $body['waypoints'][0]['distance'] = $snapM;
        $body['waypoints'][1]['distance'] = $snapM;
        Http::fake(['*/route/v1/driving/*' => Http::response($body)]);
    }

    /** @param  array<int, float|null>  $kilometres */
    protected function fakeOsrmTable(array $kilometres): void
    {
        Http::preventStrayRequests();
        $body = $this->osrmFixture('table_ok');
        $body['sources'] = [];
        $body['distances'] = [];
        $body['durations'] = [];
        foreach ($kilometres as $km) {
            $body['sources'][] = ['distance' => 3, 'name' => '', 'location' => [36.82, -1.28]];
            $body['distances'][] = [$km === null ? null : $km * 1000];
            $body['durations'][] = [$km === null ? null : (int) round($km / 22 * 3600)];
        }
        Http::fake(['*/table/v1/driving/*' => Http::response($body)]);
    }

    protected function fakeOsrmDown(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/v1/driving/*' => Http::failedConnection()]);
    }

    protected function fakeOsrm5xx(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/v1/driving/*' => Http::response([], 503)]);
    }

    protected function fakeOsrmNoSegment(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/v1/driving/*' => Http::response($this->osrmFixture('error_nosegment'), 400)]);
    }

    protected function assertNoOsrmCall(): void
    {
        Http::preventStrayRequests();
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/driving/'));
    }

    /** @return array<string, mixed> */
    protected function osrmFixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/osrm/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
