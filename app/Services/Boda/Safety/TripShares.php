<?php

declare(strict_types=1);

namespace App\Services\Boda\Safety;

use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideShare;
use App\Models\Boda\BodaSafetyContact;
use App\Models\User;
use App\Services\Boda\DispatchResult;
use App\Services\Boda\OfferTransitions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One live trip link per (ride, side, sharer). A repeat returns the same link and texts only contacts not texted yet. */
final class TripShares
{
    public const PASSENGER = 'passenger';

    public const RIDER = 'rider';

    public function __construct(private readonly SafetyTexts $texts) {}

    /**
     * Inside the caller's transaction, after OfferTransitions::lockRide.
     *
     * @return array{0: BodaRideShare, 1: string}
     */
    public function ensure(BodaRide $ride, string $side, int $userId, ?int $riderId): array
    {
        $share = BodaRideShare::where('ride_id', $ride->id)->where('side', $side)->where('user_id', $userId)->first();
        if ($share !== null) {
            return [$share, (string) $share->token_encrypted];
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $share = BodaRideShare::create([
            'brand' => $ride->brand,
            'ride_id' => $ride->id,
            'side' => $side,
            'user_id' => $userId,
            'rider_id' => $riderId,
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => $token,
        ]);

        return [$share, $token];
    }

    public static function url(BodaRide $ride, string $token): string
    {
        $base = (string) (config('boda.safety.share_urls.'.$ride->brand) ?: rtrim((string) config('app.url'), '/'));

        return $base.'/t/'.$token;
    }

    /**
     * @param  list<int>|null  $contactIds  null: all the user's contacts
     * @param  list<string>  $allowed  statuses the share may start in
     */
    public function share(BodaRide $ride, string $side, User $user, ?int $riderId, ?array $contactIds, string $locale, array $allowed, string $refusal): DispatchResult
    {
        $contacts = self::contacts((int) $user->id, $contactIds);
        if ($contacts instanceof DispatchResult) {
            return $contacts;
        }

        $locked = $this->locked($ride, $side, (int) $user->id, $riderId, $allowed, $refusal);
        if ($locked instanceof DispatchResult) {
            return $locked;
        }
        [$share, $token] = $locked;

        $url = self::url($ride, $token);
        $this->texts->deliver('share', $share, $ride, $side, (int) $user->id, $contacts,
            self::message('share', $ride, $user, $url, $locale));

        return DispatchResult::ok(['share' => ['url' => $url] + $this->texts->summary($share, $contacts, (int) $user->id)]);
    }

    /** Kills the link at once, in any status. Text rows stay (the caps still count them). */
    public function revoke(BodaRide $ride, string $side, int $userId): DispatchResult
    {
        BodaRideShare::where('ride_id', $ride->id)->where('side', $side)->where('user_id', $userId)->delete();

        return DispatchResult::ok(['share' => null]);
    }

    /**
     * The user's contacts: all of them, or the chosen ones (each must be theirs).
     *
     * @param  list<int>|null  $ids
     * @return Collection<int, BodaSafetyContact>|DispatchResult
     */
    public static function contacts(int $userId, ?array $ids): Collection|DispatchResult
    {
        $mine = BodaSafetyContact::where('user_id', $userId)->orderBy('id')->get();
        if ($ids === null) {
            return $mine;
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $unknown = array_values(array_diff($ids, $mine->pluck('id')->map(fn ($id): int => (int) $id)->all()));
        if ($unknown !== []) {
            return DispatchResult::refused(422, 'Choose your own emergency contacts.', 'unknown_contact', ['contact_ids' => $unknown]);
        }

        return $mine->whereIn('id', $ids)->values();
    }

    /** The share or SOS text in the user's language. */
    public static function message(string $key, BodaRide $ride, User $user, string $url, string $locale): string
    {
        $first = self::senderName((string) ($user->firstname ?? ''));

        return __('notifications.boda.safety.'.$key, [
            'name' => $first ?? __('notifications.boda.safety.someone', [], $locale),
            'brand' => (string) config('brands.'.$ride->brand.'.name', 'Komiut'),
            'url' => $url,
        ], $locale);
    }

    /**
     * The user-chosen name under the brand's sender ID: the first word's ASCII letters only (GSM-7, one segment,
     * no digits or links), at most 20.
     */
    public static function senderName(string $firstname): ?string
    {
        $word = (string) strtok(trim($firstname), " \t\r\n");
        $name = substr(trim((string) preg_replace("/[^A-Za-z'-]/", '', Str::ascii($word)), "'-"), 0, 20);

        return $name !== '' ? $name : null;
    }

    /**
     * Under the ride lock: still the caller's, in an allowed status, then the share.
     *
     * @param  list<string>  $allowed
     * @return array{0: BodaRideShare, 1: string}|DispatchResult
     */
    private function locked(BodaRide $ride, string $side, int $userId, ?int $riderId, array $allowed, string $refusal): array|DispatchResult
    {
        $run = fn (): array|DispatchResult => DB::transaction(function () use ($ride, $side, $userId, $riderId, $allowed, $refusal): array|DispatchResult {
            OfferTransitions::lockRide((int) $ride->id);
            $fresh = BodaRide::whereKey($ride->id)->lockForUpdate()->first();
            if (($refused = self::refuse($fresh, $side, $userId, $riderId, $allowed, $refusal)) !== null) {
                return $refused;
            }

            return $this->ensure($fresh, $side, $userId, $riderId);
        });

        try {
            return $run();
        } catch (UniqueConstraintViolationException) {
            // A concurrent first share won; its message carries the token hash, so never reported.
            return $run();
        }
    }

    /** @param  list<string>  $allowed */
    public static function refuse(?BodaRide $ride, string $side, int $userId, ?int $riderId, array $allowed, string $refusal): ?DispatchResult
    {
        $mine = $ride !== null && ($side === self::RIDER
            ? $riderId !== null && (int) $ride->rider_id === $riderId
            : (int) $ride->passenger_id === $userId);
        if (! $mine) {
            return DispatchResult::refused(404, 'That ride was not found.', 'not_found');
        }
        if (! in_array($ride->status->value, $allowed, true)) {
            return DispatchResult::refused(409, 'This ride is not under way.', $refusal, ['status' => $ride->status->value]);
        }

        return null;
    }
}
