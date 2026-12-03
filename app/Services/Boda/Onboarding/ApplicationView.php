<?php

declare(strict_types=1);

namespace App\Services\Boda\Onboarding;

use App\Enums\Boda\ItemState;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaApplicationItem;
use App\Models\Boda\BodaRider;
use App\Support\Msisdn;
use Illuminate\Http\Request;

/** The applicant's view of an application. Never an image URL, never the ID number. */
final class ApplicationView
{
    /**
     * The `application` object: {id, status, phone, plate, colour, items, ready_to_ride}.
     * Controllers wrap it: ['application' => ApplicationView::forApplicant($a, $locale)].
     *
     * @return array<string, mixed>
     */
    public static function forApplicant(BodaApplication $application, ?string $locale = null): array
    {
        $sw = $locale === 'sw';
        $byKey = ($application->relationLoaded('items') ? $application->items : $application->items()->get())->keyBy('key');

        $items = [];
        foreach (BodaApplication::ITEM_KEYS as $key) {
            /** @var BodaApplicationItem|null $item */
            $item = $byKey->get($key);
            $state = $item?->state ?? ItemState::Missing;
            $row = ['key' => $key, 'state' => $state->value];
            if ($state === ItemState::Fix) {
                $row['reason'] = $sw ? ($item->reason_sw ?: $item->reason_en) : ($item->reason_en ?: $item->reason_sw);
            }
            $items[] = $row;
        }

        $rider = $application->rider_id !== null ? BodaRider::find($application->rider_id) : null;

        return [
            'id' => (string) $application->id,
            'status' => $application->status->value,
            'phone' => Msisdn::local((string) $application->phone),
            'plate' => $application->plate,
            'colour' => $application->colour,
            'items' => $items,
            'ready_to_ride' => $rider !== null && $rider->readyToRide(),
        ];
    }

    /** 'sw' when Accept-Language prefers Swahili, else 'en'. */
    public static function localeFrom(Request $request): string
    {
        return $request->getPreferredLanguage(['en', 'sw']) === 'sw' ? 'sw' : 'en';
    }
}
