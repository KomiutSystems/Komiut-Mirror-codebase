<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Commission rules, in integer cents.
 *
 * Legacy (ride.commission_daily_cap null): percent x fare, uncapped, exactly as before.
 * Daily cap (frozen at request while boda.commission_cap_enabled): the offer shows
 * percent x fare limited by what today's cap leaves; accept freezes that as the
 * ceiling; completion charges min(ceiling, what the completion day's cap leaves).
 */
final class CommissionPolicy
{
    public const TIMEZONE = 'Africa/Nairobi';

    public function __construct(private readonly Pricing $pricing, private readonly Tariffs $tariffs) {}

    /**
     * The rider's current terms (me.commission).
     *
     * @return array{percent: float, daily_cap: ?float, currency: string}
     */
    public function terms(BodaRider $rider): array
    {
        $policy = $this->freeze($this->tariffs->for((string) $rider->brand, $rider->class));

        return [
            'percent' => $policy['commission_percent'],
            'daily_cap' => $policy['commission_daily_cap'],
            'currency' => (string) config('boda.currency', 'KES'),
        ];
    }

    /** What today's cap still leaves, or null while no cap applies. */
    public function capLeft(BodaRider $rider, CarbonInterface $at): ?float
    {
        $cap = $this->terms($rider)['daily_cap'];

        return $cap === null ? null : self::kes(max(0, self::cents($cap) - $this->used((int) $rider->id, self::day($at))));
    }

    /**
     * The policy a new ride is charged under.
     *
     * @param  array{commission_percent: float, commission_daily_cap: float}  $tariff
     * @return array{commission_percent: float, commission_daily_cap: ?float}
     */
    public function freeze(array $tariff): array
    {
        return [
            'commission_percent' => $tariff['commission_percent'],
            'commission_daily_cap' => config('boda.commission_cap_enabled', false) ? $tariff['commission_daily_cap'] : null,
        ];
    }

    /** What the rider is shown for this ride now: the offer and, frozen, the accept ceiling. */
    public function preview(BodaRide $ride, int $riderId, CarbonInterface $at): float
    {
        $want = $this->uncapped($ride);
        if ($ride->commission_daily_cap === null) {
            return self::kes($want);
        }

        return self::kes(self::limit($want, self::cents((float) $ride->commission_daily_cap), $this->used($riderId, self::day($at))));
    }

    /**
     * The charge at completion. Call under the rider's money lock so the day's total is current.
     *
     * @return array{cents: int, capped: bool}
     */
    public function charge(BodaRide $ride, int $riderId, string $day): array
    {
        if ($ride->commission_daily_cap === null) {
            // Unchanged legacy arithmetic.
            $legacy = $ride->commission_percent !== null
                ? $this->pricing->commissionAt((float) $ride->fare, (float) $ride->commission_percent)
                : $this->pricing->commission((float) $ride->fare, (string) $ride->brand, $ride->class);

            return ['cents' => self::cents($legacy), 'capped' => false];
        }

        $ceiling = $ride->commission_ceiling !== null ? self::cents((float) $ride->commission_ceiling) : $this->uncapped($ride);
        $cap = self::cents((float) $ride->commission_daily_cap);
        $used = $this->used($riderId, $day);
        $cents = self::limit($ceiling, $cap, $used);

        return ['cents' => $cents, 'capped' => $used + $cents >= $cap];
    }

    /** Commission already assessed for the rider on a Nairobi day. */
    public function used(int $riderId, string $day): int
    {
        return (int) (DB::table('boda_rider_days')->where('rider_id', $riderId)->where('day', $day)->value('commission_cents') ?? 0);
    }

    private function uncapped(BodaRide $ride): int
    {
        $percent = $ride->commission_percent ?? 0.0;

        return self::percentOf(self::cents((float) $ride->fare), (float) $percent);
    }

    public static function percentOf(int $cents, float $percent): int
    {
        // Half-up to the cent; percent has two decimals.
        return intdiv($cents * (int) round($percent * 100) + 5000, 10000);
    }

    public static function limit(int $want, int $cap, int $used): int
    {
        return max(0, min($want, $cap - $used));
    }

    /** VAT included in a commission at 16%. */
    public static function vat(int $cents): int
    {
        return intdiv($cents * 16 + 58, 116);
    }

    public static function day(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(self::TIMEZONE)->toDateString();
    }

    public static function cents(float $kes): int
    {
        return (int) round($kes * 100);
    }

    public static function kes(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
