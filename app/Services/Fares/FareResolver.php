<?php

declare(strict_types=1);

namespace App\Services\Fares;

use App\Models\FarePeriod;
use App\Models\Route;
use App\Models\RouteFare;
use App\Models\SaccoRoute;
use App\Models\Scopes\BrandScope;
use App\Models\Scopes\SaccoScope;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Single source of truth for "what does this ride cost?".
 *
 * A fare for (sacco, route, from → to) resolves as:
 *   1. a stop-pair fare attached to a PEAK PERIOD that covers this moment,
 *      highest-priority period first, else
 *   2. the base stop-pair fare from `route_fares`, else
 *   3. the SACCO's flat `sacco_routes.amount` for the whole route, when that
 *      amount is greater than zero, else
 *   4. null — meaning the SACCO hasn't priced this route; the caller must
 *      refuse rather than trust a client-supplied amount.
 *
 * A flat amount of ZERO counts as unpriced, not as free. See the note on `flat`
 * in bundle(): it is the seed value written to satisfy a NOT NULL column, and
 * reading it as a price quoted passengers free rides.
 *
 * WHOLE-ROUTE PEAK PRICING works through tier 1, not tier 3: a route's own
 * endpoints are a stop pair like any other, and both booking flows already
 * substitute (route.from_id, route.to_id) when the passenger names no stops. So
 * a SACCO that wants "the whole run costs more at 7am" prices the endpoint pair
 * against a period. sacco_routes.amount stays what it is — the untimed floor.
 *
 * CACHING AND TIME. Every fare and every period for a (sacco, route) is cached
 * as one bundle, so a price preview and a booking are cache hits. The bundle is
 * deliberately TIME-INDEPENDENT: it holds the period DEFINITIONS, and which
 * period is live is decided per request, in PHP, against Kenyan wall-clock.
 * Baking "the active price" into the cache instead would freeze whatever was
 * true when the first request of the hour landed, and a 06:00 peak would start
 * somewhere between 06:00 and 07:00 depending on traffic — the single most
 * likely way to get this wrong.
 *
 * The SaccoScope is dropped here so the result is identical whoever asks (a
 * passenger has no sacco; an admin would otherwise be filtered); the brand cache
 * prefix already namespaces entries per brand. Tenancy is enforced by the
 * explicit $saccoId argument instead.
 */
final class FareResolver
{
    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    /**
     * @param  CarbonInterface|null  $at  The moment to price at. Defaults to now.
     *                                    Passing it explicitly is what makes peak
     *                                    pricing testable without freezing clocks.
     */
    public function resolve(
        int $saccoId,
        int $routeId,
        ?int $fromPlaceId,
        ?int $toPlaceId,
        ?CarbonInterface $at = null
    ): ?float {
        return $this->quote($saccoId, $routeId, $fromPlaceId, $toPlaceId, $at)['amount'];
    }

    /** resolve() for a specific bus: its crew's price wins. See quoteForBus(). */
    public function resolveForBus(
        ?int $vehicleId,
        int $saccoId,
        int $routeId,
        ?int $fromPlaceId,
        ?int $toPlaceId,
        ?CarbonInterface $at = null
    ): ?float {
        return $this->quoteForBus($vehicleId, $saccoId, $routeId, $fromPlaceId, $toPlaceId, $at)['amount'];
    }

    /**
     * The price AND where it came from.
     *
     * resolve() returns a bare float, which is all the booking needs to charge —
     * but it makes tier 3 invisible. "This SACCO has not priced this LEG" and
     * "this SACCO charges one fare for the whole route" produce the identical
     * number through the identical code path, and the caller cannot tell them
     * apart. That is not academic: measured on route 1973, Nairobi CBD to Ruiru
     * quoted 150/= and Nairobi CBD to Thika quoted 150/= -- the same fare for
     * 21.96 km and 40.96 km, because zero stop-pairs were priced and every leg
     * fell through to the whole-route amount. A passenger riding 54% of the
     * route paid 100% of the fare, and nothing anywhere said so.
     *
     * So the fallback stays -- plenty of SACCOs genuinely do charge one fare to
     * anywhere on the route, and refusing would break them -- but it now
     * announces itself. `is_fallback` is the flag the dashboard turns into "this
     * leg is unpriced" and the passenger app can refuse to display as a real
     * price.
     *
     * A flat fare quoted for the route's OWN endpoints is not a fallback: that
     * is exactly what sacco_routes.amount means. It is only a fallback when a
     * PARTIAL leg is being charged the whole-route price.
     *
     * @return array{
     *     amount: float|null,
     *     source: string|null,
     *     is_fallback: bool,
     *     period: array{id: int, name: string}|null
     * }
     */
    public function quote(
        int $saccoId,
        int $routeId,
        ?int $fromPlaceId,
        ?int $toPlaceId,
        ?CarbonInterface $at = null
    ): array {
        $bundle = $this->bundle($saccoId, $routeId);
        $moment = $at ?? Carbon::now();

        if ($fromPlaceId !== null && $toPlaceId !== null) {
            $pair = $fromPlaceId.':'.$toPlaceId;

            // Periods are pre-sorted highest priority first, so the first one
            // that both covers this moment AND prices this pair wins. A period
            // that is live but has no price for this segment falls through to
            // the next one rather than blocking the base fare.
            foreach ($this->activePeriods($bundle, $moment) as $periodId) {
                if (isset($bundle['periodPairs'][$periodId][$pair])) {
                    return [
                        'amount' => $bundle['periodPairs'][$periodId][$pair],
                        'source' => 'peak_pair',
                        'is_fallback' => false,
                        'period' => [
                            'id' => $periodId,
                            'name' => (string) ($bundle['periodNames'][$periodId] ?? ''),
                        ],
                    ];
                }
            }

            if (array_key_exists($pair, $bundle['pairs'])) {
                return [
                    'amount' => $bundle['pairs'][$pair],
                    'source' => 'pair',
                    'is_fallback' => false,
                    'period' => null,
                ];
            }
        }

        if ($bundle['flat'] === null) {
            // Tier 4. The SACCO has not priced this route at all, and the caller
            // must refuse rather than trust a number the client sent.
            return ['amount' => null, 'source' => null, 'is_fallback' => false, 'period' => null];
        }

        return [
            'amount' => $bundle['flat'],
            'source' => 'flat',
            'is_fallback' => $this->isPartialLeg($bundle, $fromPlaceId, $toPlaceId),
            'period' => null,
        ];
    }

    /**
     * What THIS bus charges: the crew's price where they set one, else the
     * SACCO's. Every booking path charges this, and every preview that knows
     * the bus shows it, so the quote is the charge.
     *
     *   1. crew price for this exact leg
     *   2. crew whole-route price, scaling the SACCO price of this leg by
     *      crew whole-route / SACCO whole-route (rounded to 10/=); if the
     *      SACCO has no price to scale, the crew whole-route price itself
     *   3. the SACCO's quote (peak pair, pair, flat)
     *
     * `usual` is the SACCO's price, so a passenger can be shown both.
     *
     * @param  array<string, array{amount: float, set_at: ?string}>|null  $crew  preloaded BusFares for this bus and route
     * @return array{amount: float|null, source: string|null, is_fallback: bool, period: array{id: int, name: string}|null, usual: float|null, set_at: string|null}
     */
    public function quoteForBus(
        ?int $vehicleId,
        int $saccoId,
        int $routeId,
        ?int $fromPlaceId,
        ?int $toPlaceId,
        ?CarbonInterface $at = null,
        ?array $crew = null,
    ): array {
        if ($vehicleId === null) {
            // No bus: exactly quote(), including its documented "no stops is
            // the flat fare".
            $base = $this->quote($saccoId, $routeId, $fromPlaceId, $toPlaceId, $at);

            return $base + ['usual' => $base['amount'], 'set_at' => null];
        }

        // A bus with no stops named is the whole run: price the route's own
        // ends, as both booking flows do, so the quote is what booking charges.
        $bundle = $this->bundle($saccoId, $routeId);
        $ends = $bundle['endpoints'];
        $from = $fromPlaceId ?? $ends['from'];
        $to = $toPlaceId ?? $ends['to'];

        $base = $this->quote($saccoId, $routeId, $from, $to, $at);
        $sacco = $base + ['usual' => $base['amount'], 'set_at' => null];

        $crew ??= BusFares::forBus($vehicleId, $routeId);
        if ($crew === []) {
            return $sacco;
        }

        if ($from !== null && $to !== null && isset($crew[$from.':'.$to])) {
            return [
                'amount' => $crew[$from.':'.$to]['amount'], 'source' => 'crew', 'is_fallback' => false,
                'period' => null, 'usual' => $base['amount'], 'set_at' => $crew[$from.':'.$to]['set_at'],
            ];
        }

        $whole = ($ends['from'] !== null && $ends['to'] !== null) ? ($crew[$ends['from'].':'.$ends['to']] ?? null) : null;
        if ($whole === null) {
            return $sacco;
        }

        // A leg the SACCO priced keeps a SACCO-shaped price: scaled when there
        // is a whole-route price to scale against, else as the SACCO set it. A
        // free leg stays free, and a crew fare equal to the SACCO's moves nothing.
        if ($base['amount'] !== null) {
            $saccoWhole = $this->quote($saccoId, $routeId, $ends['from'], $ends['to'], $at)['amount'];
            if ($base['amount'] <= 0 || $saccoWhole === null || $saccoWhole <= 0 || (float) $whole['amount'] === (float) $saccoWhole) {
                return $sacco;
            }

            return [
                'amount' => self::roundFare($base['amount'] * $whole['amount'] / $saccoWhole),
                'source' => 'crew_scaled', 'is_fallback' => $base['is_fallback'],
                'period' => null, 'usual' => $base['amount'], 'set_at' => $whole['set_at'],
            ];
        }

        // The SACCO has no price for this leg at all: the crew's whole-route
        // price stands in, flagged as the whole-route fare on a partial leg.
        return [
            'amount' => $whole['amount'], 'source' => 'crew',
            'is_fallback' => $this->isPartialLeg($bundle, $from, $to),
            'period' => null, 'usual' => null, 'set_at' => $whole['set_at'],
        ];
    }

    /** A scaled fare in whole tens of shillings, never below 10/=. */
    public static function roundFare(float $amount): float
    {
        return (float) max(10, (int) round($amount / 10) * 10);
    }

    /**
     * Is this a leg WITHIN the route rather than the whole run?
     *
     * Both booking paths substitute the route's own endpoints when the passenger
     * names no stops, so "no stops given" arrives here as the endpoint pair and
     * is correctly not a fallback.
     *
     * @param  array<string, mixed>  $bundle
     */
    private function isPartialLeg(array $bundle, ?int $fromPlaceId, ?int $toPlaceId): bool
    {
        if ($fromPlaceId === null || $toPlaceId === null) {
            return false;
        }

        $ends = $bundle['endpoints'];

        if ($ends['from'] === null || $ends['to'] === null) {
            return false;
        }

        return $fromPlaceId !== $ends['from'] || $toPlaceId !== $ends['to'];
    }

    /**
     * Which periods cover this moment, highest priority first.
     *
     * @param  array<string, mixed>  $bundle
     * @return array<int, int> period ids
     */
    public function activePeriods(array $bundle, CarbonInterface $moment): array
    {
        $live = [];

        foreach ($bundle['periods'] as $row) {
            // Rehydrated rather than stored as models: the bundle goes through
            // the cache serialiser, and covers() is the only behaviour needed.
            $period = new FarePeriod;
            $period->forceFill($row);

            if ($period->covers($moment)) {
                $live[] = (int) $row['id'];
            }
        }

        return $live;
    }

    /**
     * The named period a price came from, for showing a passenger WHY they were
     * quoted what they were quoted. Null outside every window.
     *
     * @return array{id: int, name: string}|null
     */
    public function activePeriodFor(
        int $saccoId,
        int $routeId,
        ?int $fromPlaceId,
        ?int $toPlaceId,
        ?CarbonInterface $at = null
    ): ?array {
        if ($fromPlaceId === null || $toPlaceId === null) {
            return null;
        }

        $bundle = $this->bundle($saccoId, $routeId);
        $pair = $fromPlaceId.':'.$toPlaceId;

        foreach ($this->activePeriods($bundle, $at ?? Carbon::now()) as $periodId) {
            if (isset($bundle['periodPairs'][$periodId][$pair])) {
                return [
                    'id' => $periodId,
                    'name' => (string) ($bundle['periodNames'][$periodId] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * @return array{
     *     endpoints: array{from: int|null, to: int|null},
     *     pairs: array<string, float>,
     *     periodPairs: array<int, array<string, float>>,
     *     periods: array<int, array<string, mixed>>,
     *     periodNames: array<int, string>,
     *     flat: float|null
     * }
     */
    public function bundle(int $saccoId, int $routeId): array
    {
        // Memoised per instance: the driver fare sheet quotes every leg of a
        // route, and each quote would otherwise refetch the bundle from Redis.
        return $this->memo[$saccoId.':'.$routeId] ??= $this->store()->remember(
            $this->cacheKey($saccoId, $routeId),
            (int) config('booking.fare_cache_ttl', 3600),
            function () use ($saccoId, $routeId): array {
                // No brand: one SACCO and route has one price, whichever app
                // asks. RouteFare reaches brand via saccos.brand, which is
                // komiut for NICCO, so 2Safiri riders of its Co-op buses got
                // no stop fares and were quoted the whole-route one.
                $fares = RouteFare::withoutGlobalScope(SaccoScope::class)
                    ->withoutGlobalScope(BrandScope::class)
                    ->where('sacco_id', $saccoId)
                    ->where('route_id', $routeId)
                    ->where('status', true)
                    ->get(['from_place_id', 'to_place_id', 'amount', 'fare_period_id']);

                $pairs = [];
                $periodPairs = [];

                foreach ($fares as $fare) {
                    $pair = $fare->from_place_id.':'.$fare->to_place_id;

                    if ($fare->fare_period_id === null) {
                        $pairs[$pair] = (float) $fare->amount;

                        continue;
                    }

                    $periodPairs[(int) $fare->fare_period_id][$pair] = (float) $fare->amount;
                }

                // Sorted ONCE, here, so resolve() can stop at its first match.
                // id is the tiebreak after priority: two periods at the same
                // priority must not price differently depending on which row the
                // planner happened to return first.
                $periods = FarePeriod::withoutGlobalScope(SaccoScope::class)
                    ->where('sacco_id', $saccoId)
                    ->where('status', true)
                    ->orderByDesc('priority')
                    ->orderBy('id')
                    ->get(['id', 'name', 'days', 'start_time', 'end_time', 'priority', 'status']);

                $flat = SaccoRoute::withoutGlobalScope(SaccoScope::class)
                    ->where('sacco_id', $saccoId)
                    ->where('route_id', $routeId)
                    ->where('status', true)
                    ->value('amount');

                // The route's own endpoints, so quote() can tell a partial leg
                // from the whole run. Read unscoped for the same reason as the
                // fares above: the answer must not change with who is asking.
                $ends = Route::withoutGlobalScopes()
                    ->whereKey($routeId)
                    ->first(['from_id', 'to_id']);

                return [
                    'endpoints' => [
                        'from' => $ends?->from_id !== null ? (int) $ends->from_id : null,
                        'to' => $ends?->to_id !== null ? (int) $ends->to_id : null,
                    ],
                    'pairs' => $pairs,
                    'periodPairs' => $periodPairs,
                    'periods' => $periods->map(fn (FarePeriod $p) => [
                        'id' => (int) $p->id,
                        'name' => (string) $p->name,
                        'days' => (array) $p->days,
                        'start_time' => $p->getRawOriginal('start_time'),
                        'end_time' => $p->getRawOriginal('end_time'),
                        'priority' => (int) $p->priority,
                        'status' => true,
                    ])->all(),
                    'periodNames' => $periods->mapWithKeys(
                        fn (FarePeriod $p) => [(int) $p->id => (string) $p->name]
                    )->all(),
                    // A flat fare of 0 is NOT a price — it is the seed value.
                    // `sacco_routes.amount` is NOT NULL with no default, so
                    // RouteAPIController@addRoute writes 0 there just to make the
                    // insert succeed, and for a long time nothing could write it
                    // again. That zero then flowed out of here as `0.0`, which is
                    // not null, so every `$amount === null` guard downstream —
                    // FareAPIController's 404, addBooking's 422, the broadcast
                    // reserve refusal — read it as a real price and quoted the
                    // passenger a FREE ride for any pair the SACCO had not
                    // explicitly set.
                    //
                    // Only this tier-3 fallback is treated that way. An exact
                    // pair fare of 0 in `route_fares` stays 0: a SACCO that typed
                    // zero for one segment said something, and `addFare` accepts
                    // `min:0` deliberately. A seeded zero said nothing.
                    'flat' => ($flat !== null && (float) $flat > 0) ? (float) $flat : null,
                ];
            }
        );
    }

    /** Drop the cached bundle after a SACCO edits a fare. */
    public function forget(int $saccoId, int $routeId): void
    {
        unset($this->memo[$saccoId.':'.$routeId]);
        $this->store()->forget($this->cacheKey($saccoId, $routeId));
    }

    /**
     * The store both apps share. The default store is re-prefixed per brand
     * (BrandContext), so a fare edited on one brand's dashboard stayed stale
     * in the other app's copy for the TTL.
     */
    private function store(): CacheRepository
    {
        return config('cache.default') === 'redis' ? Cache::store('shared') : Cache::store();
    }

    /**
     * Drop every cached bundle for a SACCO.
     *
     * Editing a PERIOD changes the price of every route that prices against it,
     * and the bundles are keyed per route, so there is no single key to forget.
     * Route ids come from the SACCO's own sacco_routes — a SACCO has tens of
     * routes, not thousands, and a period edit is a rare deliberate act.
     */
    public function forgetSacco(int $saccoId): void
    {
        SaccoRoute::withoutGlobalScope(SaccoScope::class)
            ->where('sacco_id', $saccoId)
            ->pluck('route_id')
            ->each(fn ($routeId) => $this->forget($saccoId, (int) $routeId));
    }

    /**
     * v2: the bundle gained periods. The version is part of the key so a deploy
     * cannot serve a v1 bundle — which has no 'periods' index — to v2 code that
     * dereferences it.
     */
    private function cacheKey(int $saccoId, int $routeId): string
    {
        // v3: the bundle gained `endpoints`. A v2 entry left in the cache has
        // no such key, and quote() would fatal on it for the whole TTL after a
        // deploy. Bumping the version retires them instantly instead.
        // v4: moved to the shared store, built brand-blind.
        return "fares:v4:{$saccoId}:{$routeId}";
    }
}
