<?php

declare(strict_types=1);

namespace App\Services\Boda\Safety;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideShare;
use App\Models\Boda\BodaRideSos;
use App\Models\Boda\BodaSafetyContact;
use App\Models\Boda\BodaSafetyText;
use App\Services\Sms\BlessedTexts;
use App\Support\Msisdn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Share and SOS texts: claim under the caps in a short transaction, send outside it, record. */
final class SafetyTexts
{
    public function __construct(private readonly BlessedTexts $sms) {}

    /** @param  Collection<int, BodaSafetyContact>  $contacts */
    public function deliver(string $kind, BodaRideShare|BodaRideSos $target, BodaRide $ride, string $side, int $userId, Collection $contacts, string $message): void
    {
        if ($contacts->isEmpty()) {
            return;
        }

        $claimed = DB::transaction(function () use ($kind, $target, $ride, $side, $userId, $contacts): array {
            $target::query()->whereKey($target->getKey())->lockForUpdate()->value('id');
            $stale = now()->subSeconds((int) config('boda.safety.sending_stale_seconds', 120));
            $done = $this->rows($target)
                ->where(fn ($q) => $q->where('status', BodaSafetyText::SENT)
                    ->orWhere(fn ($q) => $q->where('status', BodaSafetyText::SENDING)->where('updated_at', '>', $stale)))
                ->pluck('contact_id')->map(fn ($id): int => (int) $id)->all();
            $candidates = $contacts->reject(fn (BodaSafetyContact $c): bool => in_array((int) $c->id, $done, true))
                ->sortBy('id')->values();
            if ($candidates->isEmpty()) {
                return [];
            }

            $caps = [
                'ride' => (int) config('boda.safety.texts_per_ride', 12) - BodaSafetyText::where('ride_id', $ride->id)->where('side', $side)->where('created_at', '>', now()->subDay())->count(),
                'user' => (int) config('boda.safety.texts_per_user_day', 30) - BodaSafetyText::where('user_id', $userId)->where('created_at', '>', now()->subDay())->count(),
                'global' => (int) config('boda.safety.texts_global_hour', 500) - BodaSafetyText::where('created_at', '>', now()->subHour())->count(),
            ];
            $room = max(0, min($caps));
            if ($room < $candidates->count()) {
                Log::warning('boda.safety_text_cap', ['ride_id' => (int) $ride->id, 'side' => $side, 'cap' => (string) array_search(min($caps), $caps, true)]);
            }

            $claimed = [];
            foreach ($candidates->take($room) as $contact) {
                $row = BodaSafetyText::create([
                    'brand' => $ride->brand,
                    'user_id' => $userId,
                    'ride_id' => $ride->id,
                    'side' => $side,
                    'kind' => $kind,
                    // An SOS text records the link it carried: a new link (share deleted, then SOS again) re-texts everyone.
                    'share_id' => $target instanceof BodaRideShare ? $target->id : $target->share_id,
                    'sos_id' => $target instanceof BodaRideSos ? $target->id : null,
                    'contact_id' => $contact->id,
                    'status' => BodaSafetyText::SENDING,
                ]);
                $claimed[(int) $contact->id] = ['row' => (int) $row->id, 'msisdn' => Msisdn::normalise($contact->phone)];
            }

            return $claimed;
        });
        if ($claimed === []) {
            return;
        }

        try {
            $sent = $this->sms->sendMany(array_map(fn (array $c): ?string => $c['msisdn'], $claimed), $message,
                timeout: (float) config('boda.safety.sms_timeout', 5));
        } catch (\Throwable $e) {
            Log::warning('boda.safety_send_failed', ['ride_id' => (int) $ride->id, 'exception' => $e::class]);
            $sent = [];
        }

        $ok = $failed = [];
        foreach ($claimed as $contactId => $c) {
            if (($sent[$contactId] ?? false) === true) {
                $ok[] = $c['row'];
            } else {
                $failed[] = $c['row'];
            }
        }
        if ($ok !== []) {
            BodaSafetyText::whereIn('id', $ok)->update(['status' => BodaSafetyText::SENT, 'updated_at' => now()]);
        }
        if ($failed !== []) {
            BodaSafetyText::whereIn('id', $failed)->update(['status' => BodaSafetyText::FAILED, 'updated_at' => now()]);
        }
    }

    /**
     * texted: the user's current contacts this target reached. failed: requested ones it did not (and not still sending).
     *
     * @param  Collection<int, BodaSafetyContact>  $requested
     * @return array{texted: list<int>, failed: list<int>}
     */
    public function summary(BodaRideShare|BodaRideSos $target, Collection $requested, int $userId): array
    {
        $current = BodaSafetyContact::where('user_id', $userId)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $rows = $this->rows($target)->whereNotNull('contact_id')->get(['contact_id', 'status', 'updated_at']);
        $stale = now()->subSeconds((int) config('boda.safety.sending_stale_seconds', 120));

        $texted = $rows->where('status', BodaSafetyText::SENT)->pluck('contact_id')->map(fn ($id): int => (int) $id)
            ->intersect($current)->unique()->sort()->values()->all();
        $sending = $rows->filter(fn ($r): bool => $r->status === BodaSafetyText::SENDING && $r->updated_at > $stale)
            ->pluck('contact_id')->map(fn ($id): int => (int) $id)->all();
        $failed = $requested->pluck('id')->map(fn ($id): int => (int) $id)
            ->reject(fn (int $id): bool => in_array($id, $texted, true) || in_array($id, $sending, true))
            ->unique()->sort()->values()->all();

        return ['texted' => array_values($texted), 'failed' => array_values($failed)];
    }

    /** This target's text rows. An SOS counts only texts carrying its current link. */
    private function rows(BodaRideShare|BodaRideSos $target): Builder
    {
        if ($target instanceof BodaRideShare) {
            return BodaSafetyText::where('share_id', $target->id)->where('kind', 'share');
        }

        return BodaSafetyText::where('sos_id', $target->id)->where('share_id', $target->share_id);
    }
}
