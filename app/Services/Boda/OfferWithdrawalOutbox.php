<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Enums\Boda\OfferStatus;
use App\Jobs\RelayBodaOfferWithdrawal;
use App\Models\Boda\BodaRideOffer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Throwable;

/** Durable withdrawal publication; external acceptance remains at-least-once. */
class OfferWithdrawalOutbox
{
    public const CLAIM_SECONDS = 20;

    public const ENQUEUE_SECONDS = 30;

    public function record(BodaRideOffer $offer, string $reason, ?CarbonImmutable $occurredAt = null): void
    {
        if (DB::transactionLevel() < 1 || ! in_array($reason, OfferTransitions::REASONS, true)) {
            throw new LogicException('Withdrawal recording needs a transaction and a known reason.');
        }
        $row = DB::table('boda_ride_offers as offers')
            ->join('boda_riders as riders', 'riders.id', '=', 'offers.rider_id')
            ->join('boda_rides as rides', 'rides.id', '=', 'offers.ride_id')
            ->where('offers.id', $offer->id)->where('offers.status', OfferStatus::Withdrawn->value)
            ->whereColumn('offers.brand', 'riders.brand')->whereColumn('offers.brand', 'rides.brand')
            ->first(['offers.id', 'offers.brand', 'offers.ride_id', 'offers.rider_id', 'riders.user_id']);
        if ($row === null) {
            throw new LogicException('A withdrawal must have a consistent authoritative owner.');
        }
        $occurredAt ??= CarbonImmutable::now();
        $inserted = DB::table('boda_offer_withdrawals')->insertOrIgnore([
            'offer_id' => $row->id, 'brand' => $row->brand, 'ride_id' => $row->ride_id,
            'rider_id' => $row->rider_id, 'recipient_user_id' => $row->user_id,
            'reason' => $reason, 'occurred_at' => $occurredAt, 'available_at' => $occurredAt,
        ]);
        if ($inserted === 1) {
            $id = (int) DB::table('boda_offer_withdrawals')->where('offer_id', $row->id)->value('id');
            // A failed enqueue must never turn an already committed cancellation
            // into an API failure. The independent scheduler finds this row again.
            DB::afterCommit(fn () => $this->enqueue($id));
        }
    }

    public function claim(int $id): ?stdClass
    {
        return DB::transaction(function () use ($id): ?stdClass {
            $now = CarbonImmutable::now();
            $token = (string) Str::uuid();
            $taken = $this->due($now)->where('id', $id)->update([
                'lease_token' => $token, 'lease_until' => $now->addSeconds(self::CLAIM_SECONDS),
                'attempts' => DB::raw('attempts + 1'),
            ]);

            return $taken === 1 ? DB::table('boda_offer_withdrawals')->where('id', $id)->first() : null;
        });
    }

    public function process(int $id): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Withdrawal publication cannot run inside a transaction.');
        }
        $row = $this->claim($id);
        if ($row === null) {
            return;
        }
        try {
            $publisher = app(OfferWithdrawalPublisher::class);
            $failed = [];
            // Queue the time-sensitive push before synchronous websocket I/O.
            // Either channel can fail without suppressing the healthy one.
            foreach (['push', 'broadcast'] as $stage) {
                if ($row->{$stage.'_at'} !== null) {
                    continue;
                }
                if (! $this->owned($row)->exists()) {
                    return;
                }
                // No row/ride locks survive claim(). Each channel is separately
                // recorded, so a push failure does not re-broadcast on retry.
                try {
                    $publisher->{$stage}(
                        (int) $row->recipient_user_id, (string) $row->brand, (int) $row->ride_id,
                        (int) $row->rider_id, (int) $row->offer_id, (string) $row->reason,
                        CarbonImmutable::parse($row->occurred_at),
                    );
                } catch (Throwable $error) {
                    $failed[] = $stage;
                    $this->warn('boda.offer_withdrawal_retry', ['stage' => $stage, 'exception' => $error::class]);

                    continue;
                }
                if ($this->owned($row)->update([$stage.'_at' => CarbonImmutable::now()]) !== 1) {
                    return;
                }
            }
            if ($failed !== []) {
                $this->retry($row, implode('_', $failed).'_failed');

                return;
            }
            $this->owned($row)->whereNotNull('broadcast_at')->whereNotNull('push_at')->update([
                'completed_at' => CarbonImmutable::now(), 'lease_token' => null,
                'lease_until' => null, 'last_error' => null,
            ]);
        } catch (Throwable $error) {
            $this->retry($row, 'publication_failed');
            $this->warn('boda.offer_withdrawal_retry', ['stage' => 'publication', 'exception' => $error::class]);
        }
    }

    private function retry(stdClass $row, string $error): void
    {
        // No exception text, location, free-form reason or provider payload.
        $retry = min(60, 2 ** min(6, (int) $row->attempts));
        $this->owned($row)->update([
            'lease_token' => null, 'lease_until' => null, 'enqueued_at' => null,
            'available_at' => CarbonImmutable::now()->addSeconds($retry), 'last_error' => $error,
        ]);
    }

    /** Bounded and safe on two schedulers, independently of the Redis queue. */
    public function recover(int $limit = 100): int
    {
        $ids = $this->enqueueable(CarbonImmutable::now())->orderBy('id')
            ->limit(min(1000, max(1, $limit)))->pluck('id');
        $queued = 0;
        foreach ($ids as $id) {
            $queued += (int) $this->enqueue((int) $id);
        }

        return $queued;
    }

    private function enqueue(int $id): bool
    {
        $now = CarbonImmutable::now();
        try {
            if ($this->enqueueable($now)->where('id', $id)->update(['enqueued_at' => $now]) !== 1) {
                return false;
            }
            Bus::dispatch(new RelayBodaOfferWithdrawal($id));

            return true;
        } catch (Throwable $error) {
            // Fence failure cleanup too: a delayed failed enqueue must not clear
            // a newer scheduler's publication marker.
            try {
                DB::table('boda_offer_withdrawals')->where('id', $id)->whereNull('completed_at')
                    ->where('enqueued_at', $now)->update([
                        'enqueued_at' => null, 'available_at' => $now->addSeconds(5), 'last_error' => 'enqueue_failed',
                    ]);
            } catch (Throwable) {
                // Lost DB connection: the durable row/old marker is still retried.
            }
            $this->warn('boda.offer_withdrawal_enqueue_failed', ['exception' => $error::class]);

            return false;
        }
    }

    private function enqueueable(CarbonImmutable $now): Builder
    {
        return $this->due($now)->where(fn (Builder $q) => $q->whereNull('enqueued_at')
            ->orWhere('enqueued_at', '<=', $now->subSeconds(self::ENQUEUE_SECONDS)));
    }

    private function due(CarbonImmutable $now): Builder
    {
        return DB::table('boda_offer_withdrawals')->whereNull('completed_at')->where('available_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', $now));
    }

    private function owned(stdClass $row): Builder
    {
        return DB::table('boda_offer_withdrawals')->where('id', $row->id)->where('lease_token', $row->lease_token)
            ->whereNull('completed_at')->where('lease_until', '>', CarbonImmutable::now());
    }

    private function warn(string $message, array $context): void
    {
        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            // Publication failure is durable in last_error; a failed log sink
            // must not undo the API's already-committed business success.
        }
    }
}
