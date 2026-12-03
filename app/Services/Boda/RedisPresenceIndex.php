<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Enums\Boda\RideClass;
use App\Enums\Boda\RideStatus;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderPresence;
use App\Services\Geo\GeoDistance;
use Carbon\CarbonInterface;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Presence on Redis: a ping touches Redis only. Postgres gets the fix at most
 * every presence_persist_seconds, on online/offline and from the sweep; it stays
 * the durable copy and the cold-start source. Keys (connection boda, no client prefix):
 *   boda:geo:{brand}:{class}   GEO set of online riders
 *   boda:seen:{brand}:{class}  ZSET rider => last fix epoch
 *   boda:rider:{id}            HASH lat lng heading recorded_at online ride_id last_persisted brand class ver
 *   boda:rider_user:{userId}   the rider row for a ping, 60 s
 * Times are PHP's (now()), never Redis TIME. ver is bumped by every write of
 * online or ride_id, so a value read from Postgres lands only if none raced it.
 */
final class RedisPresenceIndex implements PresenceIndex
{
    private const HASH_TTL = 86400;

    private const ROW_TTL = 60;

    /** Rider columns a ping needs. */
    private const ROW_COLUMNS = ['id', 'user_id', 'brand', 'class', 'status', 'licence_verified_at', 'licence_expires_on', 'insurance_verified_at', 'insurance_expires_on'];

    // Clears ride_id only if it still names the closed ride.
    private const RELEASE = "if redis.call('HGET', KEYS[1], 'ride_id') == ARGV[1] then redis.call('HSET', KEYS[1], 'ride_id', '') return redis.call('HINCRBY', KEYS[1], 'ver', 1) end return 0";

    // KEYS: hash, geo, seen. ARGV: ttl, id, lng, lat, score, ver read, bump, n, then n fix
    // field/value args, then guarded ones: written only if ver is still the one read.
    // On the map only if the hash says online, read here so a racing offline wins.
    // Returns the hash's online and ride_id after the write.
    private const STORE = <<<'LUA'
        local n = tonumber(ARGV[8])
        redis.call('HSET', KEYS[1], unpack(ARGV, 9, 8 + n))
        local bump = ARGV[7] == '1'
        if #ARGV > 8 + n and (redis.call('HGET', KEYS[1], 'ver') or '') == ARGV[6] then
            redis.call('HSET', KEYS[1], unpack(ARGV, 9 + n))
            bump = true
        end
        if bump then
            redis.call('HINCRBY', KEYS[1], 'ver', 1)
        end
        redis.call('EXPIRE', KEYS[1], ARGV[1])
        if redis.call('HGET', KEYS[1], 'online') == '1' then
            redis.call('GEOADD', KEYS[2], ARGV[3], ARGV[4], ARGV[2])
            redis.call('ZADD', KEYS[3], ARGV[5], ARGV[2])
        else
            redis.call('ZREM', KEYS[2], ARGV[2])
            redis.call('ZREM', KEYS[3], ARGV[2])
        end
        return redis.call('HMGET', KEYS[1], 'online', 'ride_id')
        LUA;

    public function __construct(private readonly DatabasePresenceIndex $db) {}

    public function goOnline(BodaRider $rider, float $lat, float $lng, CarbonInterface $at): PingResult
    {
        $h = $this->state($rider);
        $heading = Heading::next($h['lat'], $h['lng'], $h['heading'], $lat, $lng);

        $this->db->upsert($rider, $lat, $lng, $at, true, $heading);
        $rideId = $h['cold'] ? $h['ride_id'] : $this->healRideId((int) $rider->id, $h['ride_id']);

        // online is this call's own write; ride_id is a Postgres read an accept or close may have raced.
        $fields = $this->fix($rider, $lat, $lng, $heading, $at) + ['online' => '1', 'last_persisted' => now()->getTimestamp()];
        [$online, $rideId] = $this->store($rider, $h['ver'], $fields, ['ride_id' => (string) ($rideId ?? '')], true);

        return new PingResult(true, $this->model($rider, $lat, $lng, $heading, $at->getTimestamp(), $online), $rideId);
    }

    public function goOffline(BodaRider $rider): void
    {
        $id = (int) $rider->id;

        // Postgres first: a persist ping that read it earlier then finds ver moved.
        $this->persistOffline([$id => $this->held($id)], now());

        $this->multi(function ($tx) use ($rider, $id): void {
            $tx->zrem($this->geoKey($rider->brand, $this->classOf($rider)), (string) $id);
            $tx->zrem($this->seenKey($rider->brand, $this->classOf($rider)), (string) $id);
            $tx->hset($this->riderKey($id), 'online', '0');
            $tx->hincrby($this->riderKey($id), 'ver', 1);
            $tx->expire($this->riderKey($id), self::HASH_TTL);
        });
    }

    public function ping(BodaRider $rider, float $lat, float $lng, CarbonInterface $at, ?CarbonInterface $fixedAt): PingResult
    {
        $h = $this->state($rider);

        // A late, older fix (a phone flushing its queue) must not move the rider backwards.
        if ($fixedAt !== null && $h['recorded_at'] !== null && $fixedAt->lt(Carbon::createFromTimestamp($h['recorded_at'], (string) config('app.timezone')))) {
            return new PingResult(false, $this->model($rider, $h['lat'], $h['lng'], (int) ($h['heading'] ?? 0), $h['recorded_at'], $h['online']), $h['ride_id']);
        }

        $heading = Heading::next($h['lat'], $h['lng'], $h['heading'], $lat, $lng);
        $now = now()->getTimestamp();
        $fields = $this->fix($rider, $lat, $lng, $heading, $at);

        // online and ride_id are written only from Postgres (cold start, persist), never echoed
        // back from the read above, and only if ver says no accept, close or offline raced the read.
        $healed = null;
        if ($h['cold']) {
            $healed = [$h['online'], $h['ride_id']];
        }
        if ($h['last_persisted'] === null || $now - $h['last_persisted'] >= self::persistSeconds()) {
            $this->db->upsert($rider, $lat, $lng, $at, null, $heading);
            $fields['last_persisted'] = $now;
            if (! $h['cold']) {
                // Heals what a missed write left (Redis down at accept, online/offline taken on the fallback).
                $healed = $this->heal((int) $rider->id, $h['online'], $h['ride_id']);
            }
        }

        $guarded = $healed === null ? [] : ['online' => $healed[0] ? '1' : '0', 'ride_id' => (string) ($healed[1] ?? '')];
        [$online, $rideId] = $this->store($rider, $h['ver'], $fields, $guarded);

        return new PingResult(true, $this->model($rider, $lat, $lng, $heading, $at->getTimestamp(), $online), $rideId);
    }

    public function nearestAvailable(string $brand, RideClass $class, float $lat, float $lng, float $radiusKm, int $limit, array $excludeRiderIds, ?int $excludeUserId): array
    {
        if ($limit <= 0) {
            return [];
        }

        $excluded = array_flip(array_map('intval', $excludeRiderIds));
        $count = max(20, max($limit, (int) config('boda.max_candidates', 5)) * 4) + count($excluded);
        $freshFrom = now()->getTimestamp() - Presence::freshSeconds();
        $key = $this->geoKey($brand, $class);
        $seen = [];
        $out = [];

        // Busy, offered or unready riders stay on the map and can fill a COUNT window:
        // while it came back full and the limit is not met, search again twice as deep.
        while (true) {
            // A hair wider than asked: Redis's earth radius is not GeoDistance's; the exact cut is below.
            $hits = (array) $this->raw('GEOSEARCH', $key, 'FROMLONLAT', $lng, $lat, 'BYRADIUS', $radiusKm * 1.001, 'km', 'ASC', 'COUNT', $count, 'WITHCOORD');

            $candidates = [];
            $edge = false;
            foreach ($hits as $hit) {
                $id = (int) $hit[0];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                if (isset($excluded[$id])) {
                    continue;
                }
                $km = GeoDistance::km($lat, $lng, (float) $hit[1][1], (float) $hit[1][0]);
                if ($km <= $radiusKm) {
                    $candidates[$id] = $km;
                } else {
                    $edge = true;
                }
            }

            foreach ($this->available($brand, $class, $candidates, $freshFrom, $excludeUserId) as $id => $km) {
                $out[] = ['rider_id' => $id, 'distance_km' => round($km, 2)];
            }

            if (count($out) >= $limit || count($hits) < $count || $edge) {
                break;
            }
            $count *= 2;
        }

        return array_slice($out, 0, $limit);
    }

    /**
     * The candidates (id => km, nearest first) with a fresh fix that Postgres says can take a ride.
     *
     * @param  array<int, float>  $candidates
     * @return array<int, float>
     */
    private function available(string $brand, RideClass $class, array $candidates, int $freshFrom, ?int $excludeUserId): array
    {
        if ($candidates === []) {
            return [];
        }

        $scores = $this->raw('ZMSCORE', $this->seenKey($brand, $class), ...array_keys($candidates));
        foreach (array_keys($candidates) as $i => $id) {
            $score = $scores[$i] ?? null;
            if ($score === null || (float) $score < $freshFrom) {
                unset($candidates[$id]);
            }
        }
        if ($candidates === []) {
            return [];
        }

        $now = now();
        $ok = DB::table('boda_riders as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->join('boda_rider_presence as p', 'p.rider_id', '=', 'r.id')
            ->whereIn('r.id', array_keys($candidates))
            ->where('r.brand', $brand)
            ->where('r.class', $class->value)
            ->tap(fn ($q) => BodaRider::whereReadyToRide($q, 'r'))
            ->where('u.status', true)
            ->whereNull('u.deleted_at')
            // Postgres holds every online/offline change, so it has the last word.
            ->where('p.online', true)
            ->when($excludeUserId !== null, fn ($q) => $q->where('r.user_id', '!=', $excludeUserId))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('boda_rides as br')
                ->whereColumn('br.rider_id', 'r.id')
                ->whereIn('br.status', RideStatus::RIDER_OPEN))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('boda_ride_offers as o')
                ->whereColumn('o.rider_id', 'r.id')
                ->where('o.status', OfferStatus::Pending->value)
                ->where('o.expires_at', '>=', $now))
            ->pluck('r.id')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        return array_filter($candidates, fn (int $id): bool => isset($ok[$id]), ARRAY_FILTER_USE_KEY);
    }

    public function live(int $riderId, ?BodaRiderPresence $stored): ?BodaRiderPresence
    {
        $h = $this->held($riderId);
        if ($h === null || ($stored?->recorded_at !== null && $stored->recorded_at->getTimestamp() >= $h['recorded_at'])) {
            return $stored;
        }

        $p = $stored !== null ? clone $stored : (new BodaRiderPresence)->forceFill(['rider_id' => $riderId, 'online' => $h['online']]);

        return $p->forceFill([
            'latitude' => $h['lat'],
            'longitude' => $h['lng'],
            'heading' => $h['heading'],
            'recorded_at' => Carbon::createFromTimestamp($h['recorded_at'], (string) config('app.timezone')),
        ]);
    }

    public function rideIdFor(int $riderId): ?int
    {
        $v = $this->raw('HGET', $this->riderKey($riderId), 'ride_id');
        if ($v === null) {
            return $this->db->rideIdFor($riderId);
        }

        return $v === '' ? null : (int) $v;
    }

    public function rideAssigned(int $riderId, int $rideId): void
    {
        // On a missing hash this leaves online unset, so the next ping cold-starts from Postgres.
        $this->multi(function ($tx) use ($riderId, $rideId): void {
            $tx->hset($this->riderKey($riderId), 'ride_id', (string) $rideId);
            $tx->hincrby($this->riderKey($riderId), 'ver', 1);
            $tx->expire($this->riderKey($riderId), self::HASH_TTL);
        });
    }

    public function rideReleased(int $riderId, int $rideId): void
    {
        $this->raw('EVAL', self::RELEASE, 1, $this->riderKey($riderId), $rideId);
    }

    public function forget(int $riderId): void
    {
        $rider = BodaRider::find($riderId, ['id', 'brand', 'class']);
        if ($rider !== null) {
            $this->unmap([$riderId => $rider]);
        }
        $this->raw('DEL', $this->riderKey($riderId));
    }

    public function sweep(CarbonInterface $now): array
    {
        $cutoff = $now->getTimestamp() - (int) config('boda.offline_after_seconds', 120);

        // Silent in Redis.
        $riders = [];
        $brands = DB::table('boda_riders')->distinct()->pluck('brand');
        foreach ($brands as $brand) {
            foreach (RideClass::cases() as $class) {
                foreach ((array) $this->raw('ZRANGEBYSCORE', $this->seenKey((string) $brand, $class), '-inf', '('.$cutoff) as $id) {
                    $riders[(int) $id] = (new BodaRider)->forceFill(['id' => (int) $id, 'brand' => (string) $brand, 'class' => $class]);
                }
            }
        }

        // Online in Postgres with an old fix and nothing fresher in Redis (lost or never there).
        $dbStale = DB::table('boda_rider_presence as p')
            ->join('boda_riders as r', 'r.id', '=', 'p.rider_id')
            ->where('p.online', true)
            ->where(fn ($q) => $q->whereNull('p.recorded_at')->orWhere('p.recorded_at', '<', $now->copy()->subSeconds((int) config('boda.offline_after_seconds', 120))))
            ->get(['r.id', 'r.brand', 'r.class']);
        foreach ($dbStale as $row) {
            if (! isset($riders[(int) $row->id])) {
                $h = $this->held((int) $row->id);
                if ($h === null || $h['recorded_at'] < $cutoff) {
                    $riders[(int) $row->id] = (new BodaRider)->forceFill(['id' => (int) $row->id, 'brand' => $row->brand, 'class' => $row->class]);
                }
            }
        }

        $offline = $this->takeOffline($riders, $now);

        // A document expired or was unverified (or the rider was suspended): off the map.
        $notReady = DB::table('boda_rider_presence as p')
            ->join('boda_riders as r', 'r.id', '=', 'p.rider_id')
            ->where('p.online', true)
            ->tap(fn ($q) => BodaRider::whereNotReadyToRide($q, 'r'))
            ->get(['r.id', 'r.brand', 'r.class'])
            ->mapWithKeys(fn ($row): array => [(int) $row->id => (new BodaRider)->forceFill(['id' => (int) $row->id, 'brand' => $row->brand, 'class' => $row->class])])
            ->all();

        return ['offline' => $offline, 'not_ready' => $this->takeOffline($notReady, $now)];
    }

    public function riderForUser(int $userId): ?BodaRider
    {
        $key = $this->rowKey($userId);
        $cached = $this->raw('GET', $key);
        if (is_string($cached) && is_array($attrs = json_decode($cached, true))) {
            return (new BodaRider)->newFromBuilder($attrs);
        }

        $rider = BodaRider::where('user_id', $userId)->first(self::ROW_COLUMNS);
        if ($rider !== null) {
            $this->raw('SET', $key, (string) json_encode($rider->getAttributes()), 'EX', self::ROW_TTL);
        }

        return $rider;
    }

    public function forgetRider(int $userId): void
    {
        $this->raw('DEL', $this->rowKey($userId));
    }

    public static function persistSeconds(): int
    {
        return (int) config('boda.presence_persist_seconds', 60);
    }

    /**
     * The hash, or the Postgres copy when the hash is missing or partial
     * (first ping, TTL, eviction): cold is then true.
     *
     * @return array{cold: bool, lat: ?float, lng: ?float, heading: ?int, recorded_at: ?int, online: bool, ride_id: ?int, last_persisted: ?int, ver: string}
     */
    private function state(BodaRider $rider): array
    {
        $id = (int) $rider->id;
        [$lat, $lng, $heading, $at, $online, $ride, $persisted, $ver] = $this->raw('HMGET', $this->riderKey($id), 'lat', 'lng', 'heading', 'recorded_at', 'online', 'ride_id', 'last_persisted', 'ver');
        $ver = (string) ($ver ?? '');

        if ($online === null || $ride === null) {
            $p = BodaRiderPresence::find($id);

            return [
                'cold' => true,
                'lat' => $p?->latitude,
                'lng' => $p?->longitude,
                'heading' => $p?->heading,
                'recorded_at' => $p?->recorded_at?->getTimestamp(),
                'online' => (bool) ($p?->online ?? false),
                'ride_id' => $this->db->rideIdFor($id),
                'last_persisted' => null,
                'ver' => $ver,
            ];
        }

        return [
            'cold' => false,
            'lat' => $lat !== null ? (float) $lat : null,
            'lng' => $lng !== null ? (float) $lng : null,
            'heading' => $heading !== null ? (int) $heading : null,
            'recorded_at' => $at !== null ? (int) $at : null,
            'online' => $online === '1',
            'ride_id' => $ride === '' ? null : (int) $ride,
            'last_persisted' => $persisted !== null ? (int) $persisted : null,
            'ver' => $ver,
        ];
    }

    /**
     * The last fix in the hash, or null.
     *
     * @return ?array{lat: float, lng: float, heading: int, recorded_at: int, online: bool}
     */
    private function held(int $riderId): ?array
    {
        [$lat, $lng, $heading, $at, $online] = $this->raw('HMGET', $this->riderKey($riderId), 'lat', 'lng', 'heading', 'recorded_at', 'online');
        if ($lat === null || $lng === null || $at === null) {
            return null;
        }

        return ['lat' => (float) $lat, 'lng' => (float) $lng, 'heading' => (int) $heading, 'recorded_at' => (int) $at, 'online' => $online === '1'];
    }

    /** Postgres's open ride for the rider; the held value if that read fails. */
    private function healRideId(int $riderId, ?int $held): ?int
    {
        try {
            return $this->db->rideIdFor($riderId);
        } catch (\Throwable $e) {
            report($e);

            return $held;
        }
    }

    /**
     * Postgres's online and open ride, in one read; the held values if it fails.
     *
     * @return array{0: bool, 1: ?int}
     */
    private function heal(int $riderId, bool $online, ?int $rideId): array
    {
        try {
            $row = DB::table('boda_rider_presence as p')
                ->where('p.rider_id', $riderId)
                ->select('p.online')
                ->selectSub(fn ($q) => $q->from('boda_rides')->select('id')->where('rider_id', $riderId)->whereIn('status', RideStatus::RIDER_OPEN)->limit(1), 'ride_id')
                ->first();

            return $row === null ? [$online, $rideId] : [(bool) $row->online, $row->ride_id !== null ? (int) $row->ride_id : null];
        } catch (\Throwable $e) {
            report($e);

            return [$online, $rideId];
        }
    }

    /**
     * Off the map in Redis, online=false (with the newest fix) in Postgres.
     *
     * @param  array<int, BodaRider>  $riders  by id
     */
    private function takeOffline(array $riders, CarbonInterface $now): int
    {
        if ($riders === []) {
            return 0;
        }

        $held = [];
        foreach (array_keys($riders) as $id) {
            $held[$id] = $this->held($id);
        }

        // Postgres first, as in goOffline.
        $switched = $this->persistOffline($held, $now);

        $this->unmap($riders);
        $this->multi(function ($tx) use ($riders): void {
            foreach (array_keys($riders) as $id) {
                $tx->hset($this->riderKey($id), 'online', '0');
                $tx->hincrby($this->riderKey($id), 'ver', 1);
                $tx->expire($this->riderKey($id), self::HASH_TTL);
            }
        });

        return $switched;
    }

    /**
     * online=false, and the hash's fix where it is newer than the row's. Returns rows switched off.
     *
     * @param  array<int, ?array{lat: float, lng: float, heading: int, recorded_at: int, online: bool}>  $held  by rider id
     */
    private function persistOffline(array $held, CarbonInterface $now): int
    {
        foreach ($held as $id => $h) {
            if ($h === null) {
                continue;
            }
            $at = Carbon::createFromTimestamp($h['recorded_at'], (string) config('app.timezone'));
            DB::table('boda_rider_presence')
                ->where('rider_id', $id)
                ->where(fn ($q) => $q->whereNull('recorded_at')->orWhere('recorded_at', '<', $at))
                ->update(['latitude' => $h['lat'], 'longitude' => $h['lng'], 'heading' => $h['heading'], 'recorded_at' => $at]);
        }

        return DB::table('boda_rider_presence')
            ->whereIn('rider_id', array_keys($held))
            ->where('online', true)
            ->update(['online' => false, 'updated_at' => $now]);
    }

    /** @param  array<int, BodaRider>  $riders  by id */
    private function unmap(array $riders): void
    {
        $byKey = [];
        foreach ($riders as $id => $r) {
            $byKey[$r->brand.'|'.$this->classOf($r)->value][] = (string) $id;
        }

        $this->multi(function ($tx) use ($byKey): void {
            foreach ($byKey as $k => $ids) {
                [$brand, $class] = explode('|', $k, 2);
                $tx->zrem($this->geoKey($brand, RideClass::from($class)), ...$ids);
                $tx->zrem($this->seenKey($brand, RideClass::from($class)), ...$ids);
            }
        });
    }

    /** @return array<string, string|int|float> */
    private function fix(BodaRider $rider, float $lat, float $lng, int $heading, CarbonInterface $at): array
    {
        return [
            'lat' => $lat,
            'lng' => $lng,
            'heading' => $heading,
            'recorded_at' => $at->getTimestamp(),
            'brand' => (string) $rider->brand,
            'class' => $this->classOf($rider)->value,
        ];
    }

    /**
     * HSET + EXPIRE, and GEOADD + ZADD when online, atomically in one round
     * trip (a MULTI costs a round trip per command on predis and phpredis).
     * $guarded lands only if the hash's ver is still $ver; $bump marks $fields
     * as an online/ride_id write of its own. Returns the hash's online and ride_id.
     *
     * @param  array<string, string|int|float>  $fields
     * @param  array<string, string>  $guarded
     * @return array{0: bool, 1: ?int}
     */
    private function store(BodaRider $rider, string $ver, array $fields, array $guarded = [], bool $bump = false): array
    {
        $class = $this->classOf($rider);
        $pairs = static function (array $kv): array {
            $out = [];
            foreach ($kv as $k => $v) {
                $out[] = $k;
                $out[] = $v;
            }

            return $out;
        };
        $fix = $pairs($fields);

        [$online, $ride] = $this->raw('EVAL', self::STORE, 3,
            $this->riderKey((int) $rider->id), $this->geoKey($rider->brand, $class), $this->seenKey($rider->brand, $class),
            self::HASH_TTL, (int) $rider->id, $fields['lng'], $fields['lat'], $fields['recorded_at'], $ver, $bump ? '1' : '0', count($fix),
            ...$fix, ...$pairs($guarded),
        );

        return [$online === '1', $ride === null || $ride === '' ? null : (int) $ride];
    }

    private function model(BodaRider $rider, ?float $lat, ?float $lng, int $heading, ?int $at, bool $online): BodaRiderPresence
    {
        $p = (new BodaRiderPresence)->forceFill([
            'rider_id' => (int) $rider->id,
            'brand' => $rider->brand,
            'online' => $online,
            'latitude' => $lat,
            'longitude' => $lng,
            'heading' => $heading,
            'recorded_at' => $at !== null ? Carbon::createFromTimestamp($at, (string) config('app.timezone')) : null,
        ]);
        $p->exists = true;

        return $p;
    }

    private function classOf(BodaRider $rider): RideClass
    {
        $class = $rider->class;

        return $class instanceof RideClass ? $class : RideClass::from((string) $class);
    }

    /** One MULTI/EXEC; an aborted one (EXECABORT, OOM) throws. */
    private function multi(\Closure $fn): void
    {
        if ($this->redis()->transaction($fn) === false) {
            throw new PresenceRedisError('MULTI aborted');
        }
    }

    /** A raw command: same keys and replies on phpredis and predis. Nil is null. */
    private function raw(string|int|float ...$args): mixed
    {
        $args = array_map(fn ($a): string => (string) $a, $args);
        $client = $this->redis()->client();

        if ($client instanceof \Redis) {
            $client->clearLastError();
            $out = $client->rawCommand(...$args);
            if ($out === false && ($err = $client->getLastError()) !== null) {
                throw new PresenceRedisError($err);
            }
        } else {
            $out = $client->executeRaw($args, $error);
            if ($error) {
                throw new PresenceRedisError((string) $out);
            }
        }

        return self::nil($out);
    }

    private static function nil(mixed $v): mixed
    {
        if ($v === false) {
            return null;
        }

        return is_array($v) ? array_map(self::nil(...), $v) : $v;
    }

    private function redis(): Connection
    {
        return Redis::connection((string) config('boda.presence_redis_connection', 'boda'));
    }

    private function geoKey(string $brand, RideClass $class): string
    {
        return "boda:geo:{$brand}:{$class->value}";
    }

    private function seenKey(string $brand, RideClass $class): string
    {
        return "boda:seen:{$brand}:{$class->value}";
    }

    private function riderKey(int $id): string
    {
        return "boda:rider:{$id}";
    }

    private function rowKey(int $userId): string
    {
        return "boda:rider_user:{$userId}";
    }
}
