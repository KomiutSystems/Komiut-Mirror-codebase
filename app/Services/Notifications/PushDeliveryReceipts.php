<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Per-device acceptance receipts, not a guarantee of device delivery or HTTP exactly-once. */
class PushDeliveryReceipts
{
    public const CLAIM_SECONDS = 20;

    public const RETENTION_DAYS = 7;

    public static function key(int $userId, string $eventIdentity, string $token): string
    {
        return hash('sha256', json_encode([$userId, $eventIdentity, hash('sha256', $token)], JSON_THROW_ON_ERROR));
    }

    /** The transaction ends before OAuth/HTTP; a token fences late worker completions. */
    public function claim(string $key, CarbonImmutable $createdAt): ?string
    {
        if ($createdAt->addDays(self::RETENTION_DAYS)->lte(now())) {
            return null;
        }

        return DB::transaction(function () use ($key, $createdAt): ?string {
            $now = CarbonImmutable::now();
            DB::table('push_delivery_receipts')->insertOrIgnore([
                'delivery_key' => $key,
                'expires_at' => $createdAt->addDays(self::RETENTION_DAYS),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $claim = (string) Str::uuid();
            $taken = DB::table('push_delivery_receipts')->where('delivery_key', $key)
                ->whereNull('completed_at')->where('expires_at', '>', $now)
                ->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<=', $now))
                ->update([
                    'claim_token' => $claim,
                    'claimed_until' => $now->addSeconds(self::CLAIM_SECONDS),
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => $now,
                ]);

            return $taken === 1 ? $claim : null;
        });
    }

    public function complete(string $key, string $claim, string $outcome): bool
    {
        $now = CarbonImmutable::now();

        return DB::table('push_delivery_receipts')->where('delivery_key', $key)->where('claim_token', $claim)
            ->whereNull('completed_at')->where('claimed_until', '>', $now)->update([
                'accepted_at' => $outcome === 'accepted' ? $now : null,
                'completed_at' => $now,
                'outcome' => $outcome,
                'claim_token' => null,
                'claimed_until' => null,
                'updated_at' => $now,
            ]) === 1;
    }

    public function stillOwned(string $key, string $claim): bool
    {
        return DB::table('push_delivery_receipts')->where('delivery_key', $key)->where('claim_token', $claim)
            ->whereNull('completed_at')->where('claimed_until', '>', now())->exists();
    }

    public function release(string $key, string $claim): void
    {
        DB::table('push_delivery_receipts')->where('delivery_key', $key)->where('claim_token', $claim)
            ->whereNull('completed_at')
            ->update(['claim_token' => null, 'claimed_until' => null, 'updated_at' => now()]);
    }

    public function prune(int $batch = 1000): int
    {
        $batch = min(1000, max(1, $batch));
        $cutoff = CarbonImmutable::now();
        $ceiling = DB::table('push_delivery_receipts')->max('id');
        if ($ceiling === null) {
            return 0;
        }
        $deleted = 0;
        do {
            $ids = DB::table('push_delivery_receipts')->where('id', '<=', $ceiling)
                ->where('expires_at', '<=', $cutoff)->orderBy('id')->limit($batch)->pluck('id');
            $deleted += DB::table('push_delivery_receipts')->whereIn('id', $ids)->delete();
        } while ($ids->count() === $batch);

        return $deleted;
    }
}
