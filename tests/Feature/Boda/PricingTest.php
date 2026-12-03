<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Enums\Boda\RideClass;
use App\Models\Boda\BodaTariffChange;
use App\Services\Boda\Pricing;
use App\Services\Boda\Tariffs;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Upfront fare: straight line x 1.35, 22 km/h, rounded to the nearest 10, never under the minimum. */
final class PricingTest extends QueueTestCase
{
    use BodaFixtures;

    /** 1 degree of latitude in km on GeoDistance's sphere. */
    private const KM_PER_DEG = 111.19508;

    #[Test]
    public function a_quote_is_road_distance_time_and_fare_rounded_to_ten(): void
    {
        // 10.0 km straight north -> 13.5 km road, ceil(13.5/22*60) = 37 min.
        // 50 + 30*13.5 + 3*37 = 566 -> 570.
        $q = app(Pricing::class)->quote(0.0, 36.8, 10 / self::KM_PER_DEG, 36.8, 'testing');

        $this->assertSame(13.5, $q['distance_km']);
        $this->assertSame(37, $q['duration_minutes']);
        $this->assertSame(570.0, $q['fare']);
        $this->assertSame('KES', $q['currency']);
    }

    #[Test]
    public function a_short_hop_costs_the_minimum_fare(): void
    {
        // 0.5 km -> 0.7 km road, 2 min, 50 + 21 + 6 = 77 -> 80, under the 100 minimum.
        $q = app(Pricing::class)->quote(0.0, 36.8, 0.5 / self::KM_PER_DEG, 36.8, 'testing');

        $this->assertSame(0.7, $q['distance_km']);
        $this->assertSame(2, $q['duration_minutes']);
        $this->assertSame(100.0, $q['fare']);
    }

    #[Test]
    public function the_same_spot_is_one_minute_at_the_minimum(): void
    {
        $q = app(Pricing::class)->quote(-1.28, 36.82, -1.28, 36.82, 'testing');

        $this->assertSame(0.0, $q['distance_km']);
        $this->assertSame(1, $q['duration_minutes']);
        $this->assertSame(100.0, $q['fare']);
    }

    #[Test]
    public function a_brand_tariff_overrides_the_defaults_and_every_change_is_logged(): void
    {
        $tariffs = app(Tariffs::class);
        $this->assertSame(15.0, $tariffs->for('testing', RideClass::Boda)['commission_percent']);

        $admin = $this->makeUser();
        $tariffs->update('testing', RideClass::Boda, ['per_km' => 40, 'commission_percent' => 10, 'bogus' => 1], $admin);

        $t = $tariffs->for('testing', RideClass::Boda);
        $this->assertSame(40.0, $t['per_km']);
        $this->assertSame(10.0, $t['commission_percent']);
        $this->assertSame(50.0, $t['base_fare']);
        $this->assertArrayNotHasKey('bogus', $t);

        // Another brand still prices off the defaults.
        $this->assertSame(30.0, $tariffs->for('other', RideClass::Boda)['per_km']);

        // 10 km -> 13.5 km, 37 min: 50 + 40*13.5 + 3*37 = 701 -> 700.
        $this->assertSame(700.0, app(Pricing::class)->quote(0.0, 36.8, 10 / self::KM_PER_DEG, 36.8, 'testing')['fare']);
        $this->assertSame(35.0, app(Pricing::class)->commission(350, 'testing'));

        $change = BodaTariffChange::sole();
        $this->assertNull($change->before);
        $this->assertSame(40.0, (float) $change->after['per_km']);
        $this->assertSame($admin->id, $change->user_id);
        $this->assertSame('testing', $change->brand);

        $tariffs->update('testing', RideClass::Boda, ['per_km' => 35], $admin);
        $this->assertSame(2, BodaTariffChange::count());
        $this->assertSame(40.0, (float) BodaTariffChange::orderByDesc('id')->first()->before['per_km']);
    }
}
