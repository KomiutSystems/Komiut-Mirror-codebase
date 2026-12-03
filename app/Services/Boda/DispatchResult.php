<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;

/** What a boda service did: controllers return response()->json($r->body, $r->status). */
final class DispatchResult
{
    /** @param  array<string, mixed>  $body */
    private function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly array $body,
        public readonly ?BodaRide $ride = null,
        public readonly ?BodaRideOffer $offer = null,
    ) {}

    /** @param  array<string, mixed>  $body */
    public static function ok(array $body, int $status = 200, ?BodaRide $ride = null, ?BodaRideOffer $offer = null): self
    {
        return new self(true, $status, $body, $ride, $offer);
    }

    /**
     * {error, reason, ...extra} with 409 (state conflict), 422, 403 or 404.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function refused(int $status, string $error, string $reason, array $extra = [], ?BodaRide $ride = null): self
    {
        return new self(false, $status, ['error' => $error, 'reason' => $reason] + $extra, $ride);
    }

    public function reason(): ?string
    {
        return $this->ok ? null : ($this->body['reason'] ?? null);
    }
}
