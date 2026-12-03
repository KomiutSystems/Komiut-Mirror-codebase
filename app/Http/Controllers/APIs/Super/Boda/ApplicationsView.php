<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Models\AuditLog;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Support\Msisdn;
use Illuminate\Support\Facades\URL;

/** Staff JSON for rider applications. The full record holds the decrypted ID number: Review Boda only. */
final class ApplicationsView
{
    public const IMAGE_ROUTE = 'boda-kyc.image';

    /** @return array<string, mixed> */
    public static function row(BodaApplication $a): array
    {
        $byKey = $a->items->keyBy('key');

        return [
            'id' => (string) $a->id,
            'brand' => $a->brand,
            'status' => $a->status->value,
            'phone' => Msisdn::local((string) $a->phone),
            'plate' => $a->plate,
            'colour' => $a->colour,
            'flags' => (object) ($a->flags ?? []),
            'submitted_at' => BodaAdminView::time($a->submitted_at),
            'items' => array_map(fn (string $k): array => [
                'key' => $k,
                'state' => $byKey->get($k)?->state->value ?? 'missing',
            ], BodaApplication::ITEM_KEYS),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(BodaApplication $a, int $staffId): array
    {
        $byKey = $a->items->keyBy('key');
        $minutes = (int) config('boda.onboarding.image_url_minutes', 5);

        $items = array_map(function (string $k) use ($a, $byKey, $staffId, $minutes): array {
            /** @var BodaApplicationItem|null $item */
            $item = $byKey->get($k);

            return [
                'key' => $k,
                'state' => $item?->state->value ?? 'missing',
                'reason_en' => $item?->reason_en,
                'reason_sw' => $item?->reason_sw,
                'uploaded_at' => BodaAdminView::time($item?->uploaded_at),
                'reviewed_by' => $item?->reviewed_by,
                'reviewed_at' => BodaAdminView::time($item?->reviewed_at),
                'image_url' => $item !== null && $item->hasFile() ? self::imageUrl($a, $k, $staffId, $minutes) : null,
            ];
        }, BodaApplication::ITEM_KEYS);

        return [
            'id' => (string) $a->id,
            'brand' => $a->brand,
            'status' => $a->status->value,
            'phone' => Msisdn::local((string) $a->phone),
            'plate' => $a->plate,
            'colour' => $a->colour,
            'flags' => (object) ($a->flags ?? []),
            'reapply_count' => (int) $a->reapply_count,
            'submitted_at' => BodaAdminView::time($a->submitted_at),
            'decided_at' => BodaAdminView::time($a->decided_at),
            'decided_by' => $a->decided_by,
            'decision_reason' => $a->decision_reason,
            'user_id' => $a->user_id,
            'rider_id' => $a->rider_id,
            'identity' => [
                'national_id' => $a->national_id,
                'id_name' => $a->id_name,
            ],
            'documents' => [
                'licence_number' => $a->licence_number,
                'licence_expires_on' => $a->licence_expires_on?->toDateString(),
                'licence_verified_at' => BodaAdminView::time($a->licence_verified_at),
                'insurer' => $a->insurer,
                'insurance_number' => $a->insurance_number,
                'insurance_expires_on' => $a->insurance_expires_on?->toDateString(),
                'insurance_verified_at' => BodaAdminView::time($a->insurance_verified_at),
            ],
            'items' => $items,
            'history' => self::history($a),
            'last_activity_at' => BodaAdminView::time($a->last_activity_at),
            'created_at' => BodaAdminView::time($a->created_at),
        ];
    }

    /** Relative, signed for this staff member, short-lived: /api/boda-kyc/{id}/{key}?expires=..&staff=..&signature=.. */
    public static function imageUrl(BodaApplication $a, string $key, int $staffId, int $minutes = 5): string
    {
        return URL::temporarySignedRoute(
            self::IMAGE_ROUTE,
            now()->addMinutes($minutes),
            ['application' => (string) $a->id, 'key' => $key, 'staff' => $staffId],
            absolute: false,
        );
    }

    /** @return list<array<string, mixed>> */
    private static function history(BodaApplication $a): array
    {
        return AuditLog::query()
            ->where('subject_type', 'boda_application')
            ->where('subject_id', (string) $a->id)
            ->where('action', 'like', 'boda.application.%')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (AuditLog $l): array => [
                'action' => $l->action,
                'actor_id' => $l->actor_id !== null ? (int) $l->actor_id : null,
                'actor' => $l->actor_label,
                'data' => $l->data,
                'at' => BodaAdminView::time($l->created_at),
            ])->values()->all();
    }
}
