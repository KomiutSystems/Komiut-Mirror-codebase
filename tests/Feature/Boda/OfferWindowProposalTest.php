<?php

declare(strict_types=1);

namespace Tests\Feature\Boda;

use App\Models\Boda\BodaTariff;
use App\Models\Boda\BodaTariffChange;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

final class OfferWindowProposalTest extends QueueTestCase
{
    use BodaFixtures;

    #[Test]
    public function proposal_reads_one_brand_override_and_never_changes_tariffs_or_existing_offers(): void
    {
        Http::preventStrayRequests();
        config(['brands.testing' => [], 'brands.other' => []]);
        $one = BodaTariff::create(['brand' => 'testing', 'class' => 'boda'] + config('boda.tariff') + ['updated_by' => null]);
        $one->forceFill(['offer_seconds' => 17, 'per_km' => 42])->save();
        $other = BodaTariff::create(['brand' => 'other', 'class' => 'boda'] + config('boda.tariff'));
        $other->forceFill(['offer_seconds' => 44])->save();
        $rider = $this->riderNearPickup(0.4);
        $ride = $this->requestRide($this->makePassenger());
        $offer = $this->pendingOffer($ride);
        $before = [$one->fresh()->getAttributes(), $other->fresh()->getAttributes(), $offer->getAttributes()];
        $auditCount = BodaTariffChange::count();

        $this->assertSame(0, Artisan::call('boda:propose-offer-window', ['--brand' => 'testing']));
        $proposal = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($proposal['applied']);
        $this->assertTrue($proposal['requires_owner_review']);
        $this->assertSame('testing', $proposal['scope']['brand']);
        $this->assertSame($one->id, $proposal['scope']['row_id']);
        $this->assertSame('brand_override', $proposal['scope']['source']);
        $this->assertSame(17, $proposal['scope']['before']['offer_seconds']);
        $this->assertSame(30, $proposal['proposed']['offer_seconds']);
        $this->assertSame(42, $proposal['proposed']['per_km']);
        $this->assertSame(64, strlen($proposal['snapshot_sha256']));
        $this->assertSame($before, [$one->fresh()->getAttributes(), $other->fresh()->getAttributes(), $offer->fresh()->getAttributes()]);
        $this->assertSame($auditCount, BodaTariffChange::count());
    }

    #[Test]
    public function proposal_includes_config_defaults_without_creating_a_brand_override(): void
    {
        config(['brands.testing' => [], 'boda.tariff.offer_seconds' => 22]);
        $count = BodaTariff::count();
        $this->assertSame(0, Artisan::call('boda:propose-offer-window', ['--brand' => 'testing']));
        $proposal = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('config_defaults', $proposal['scope']['source']);
        $this->assertNull($proposal['scope']['row_id']);
        $this->assertNull($proposal['scope']['updated_at']);
        $this->assertSame(22, $proposal['scope']['before']['offer_seconds']);
        $this->assertSame(30, $proposal['proposed']['offer_seconds']);
        $this->assertSame($count, BodaTariff::count());
        $this->assertSame(22, config('boda.tariff.offer_seconds'));
    }

    #[Test]
    public function proposal_refuses_an_implicit_unknown_or_unbounded_scope(): void
    {
        foreach ([[], ['--brand' => 'unknown'], ['--brand' => 'testing', '--class' => '*'], ['--brand' => '*']] as $options) {
            $this->assertSame(2, Artisan::call('boda:propose-offer-window', $options));
        }
        $this->assertSame(0, BodaTariff::count());
    }

    #[Test]
    public function commission_cap_proposal_changes_only_rate_and_cap_and_writes_nothing(): void
    {
        config(['brands.testing' => []]);
        $one = BodaTariff::create(['brand' => 'testing', 'class' => 'boda'] + config('boda.tariff'));
        $before = $one->fresh()->getAttributes();

        $this->assertSame(0, Artisan::call('boda:propose-commission-cap', ['--brand' => 'testing']));
        $proposal = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($proposal['applied']);
        $this->assertEquals(9, $proposal['proposed']['commission_percent']);
        $this->assertEquals(200, $proposal['proposed']['commission_daily_cap']);
        $this->assertSame(array_diff_key($proposal['scope']['before'], array_flip(['commission_percent', 'commission_daily_cap'])),
            array_diff_key($proposal['proposed'], array_flip(['commission_percent', 'commission_daily_cap'])));
        $this->assertSame($before, $one->fresh()->getAttributes());
        $this->assertSame(2, Artisan::call('boda:propose-commission-cap', ['--brand' => 'unknown']));
    }
}
