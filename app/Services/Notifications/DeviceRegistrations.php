<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Boda\BodaRider;
use App\Models\FirebaseToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DeviceRegistrations
{
    /** Claim one install and retire its superseded legacy rows. */
    public function register(User $user, string $token, array $attributes = []): FirebaseToken
    {
        $data = Validator::make(['token' => $token] + array_intersect_key($attributes, array_flip([
            'platform', 'locale', 'role', 'device_id',
        ])), [
            'token' => 'required|string|max:255',
            'platform' => 'sometimes|nullable|string|max:20',
            'locale' => 'sometimes|nullable|string|in:en,sw',
            'role' => 'sometimes|nullable|string|in:passenger,rider',
            'device_id' => 'sometimes|nullable|string|max:255',
        ])->validate();
        if (($data['role'] ?? null) === 'rider' && ! BodaRider::where('user_id', $user->id)->exists()) {
            throw new HttpResponseException(response()->json([
                'error' => 'You are not registered as a rider.', 'reason' => 'not_a_rider',
            ], 403));
        }

        $brand = Context::get('brand');
        $brand = is_string($brand) && $brand !== '' ? $brand : null;
        $key = hash('sha256', $token);

        return DB::transaction(function () use ($user, $token, $data, $brand, $key): FirebaseToken {
            // A conflicting upsert keeps the row locked too: logout cannot delete it before the read.
            DB::table('firebase_tokens')->upsert([
                'firebase_token' => $token, 'registration_key' => $key,
                'user_id' => $user->id, 'brand' => $brand,
                'role' => null, 'platform' => null, 'locale' => null, 'device_id' => null,
                'created_at' => now(), 'updated_at' => now(),
            ], ['registration_key'], ['registration_key']);
            $device = FirebaseToken::where('registration_key', $key)->lockForUpdate()->firstOrFail();
            if ((string) $device->firebase_token !== $token) {
                throw new RuntimeException('Device registration key conflict.');
            }

            if ($device->locale === null && $device->platform === null && $device->device_id === null) {
                // Preserve this owner's existing install preferences when a legacy login claims it.
                $legacy = FirebaseToken::where('firebase_token', $token)->where('id', '!=', $device->id)
                    ->where('user_id', $user->id)
                    ->where(fn (Builder $query) => $query->where('brand', $brand)->orWhereNull('brand'))
                    ->orderByRaw('CASE WHEN brand = ? THEN 0 ELSE 1 END', [$brand])
                    ->orderByRaw('updated_at IS NULL')
                    ->orderByDesc('updated_at')->orderByDesc('id')->first();
                if ($legacy !== null) {
                    $device->forceFill($legacy->only(['platform', 'locale', 'device_id']));
                }
            }

            $sameOwner = (int) $device->user_id === (int) $user->id && $device->brand === $brand;
            $device->forceFill([
                'user_id' => $user->id, 'brand' => $brand,
                'role' => array_key_exists('role', $data) ? $data['role'] : ($sameOwner ? $device->role : null),
                'platform' => array_key_exists('platform', $data) ? $data['platform'] : ($sameOwner ? $device->platform : null),
                'locale' => $data['locale'] ?? ($sameOwner ? ($device->locale ?? 'en') : 'en'),
                'device_id' => array_key_exists('device_id', $data) ? $data['device_id'] : ($sameOwner ? $device->device_id : null),
            ])->save();
            FirebaseToken::where('firebase_token', $token)->where('id', '!=', $device->id)->delete();

            return $device;
        }, 3);
    }

    /** @return Collection<int, FirebaseToken> */
    public function forRecipient(int $userId, ?string $audience = null): Collection
    {
        $devices = $this->eligible($userId, $audience)->orderBy('id')->get();
        $candidates = $this->candidates($userId, $audience)->distinct()->count('firebase_token');
        $this->logSuppressed(max(0, $candidates - $devices->count()));

        return $devices;
    }

    /** Re-read the install; the queued row id may have been replaced by its first claim. */
    public function currentForDelivery(int $deviceId, int $expectedUserId, string $expectedToken, ?string $audience = null): ?FirebaseToken
    {
        $device = $this->eligible($expectedUserId, $audience)->where('firebase_token', $expectedToken)->first();
        if ($device === null) {
            $this->logSuppressed(1);
        }

        return $device;
    }

    private function eligible(int $userId, ?string $audience): Builder
    {
        // Resolve the newest raw-token row globally before checking its owner/role.
        // Null timestamps are oldest; id breaks ties, including two null timestamps.
        return $this->candidates($userId, $audience)->whereNotExists(function ($newer): void {
            $newer->selectRaw('1')->from('firebase_tokens as newer_device')
                ->whereColumn('newer_device.firebase_token', 'firebase_tokens.firebase_token')
                ->where(function ($query): void {
                    $query->whereColumn('newer_device.updated_at', '>', 'firebase_tokens.updated_at')
                        ->orWhere(fn ($query) => $query->whereNotNull('newer_device.updated_at')->whereNull('firebase_tokens.updated_at'))
                        ->orWhere(function ($query): void {
                            $query->whereColumn('newer_device.id', '>', 'firebase_tokens.id')
                                ->where(fn ($query) => $query->whereColumn('newer_device.updated_at', 'firebase_tokens.updated_at')
                                    ->orWhere(fn ($query) => $query->whereNull('newer_device.updated_at')->whereNull('firebase_tokens.updated_at')));
                        });
                });
        });
    }

    private function candidates(int $userId, ?string $audience): Builder
    {
        $query = FirebaseToken::where('user_id', $userId);
        if ($audience === null) {
            return $query;
        }
        if (! in_array($audience, ['passenger', 'rider'], true)) {
            throw new InvalidArgumentException('Unsupported device audience.');
        }

        return $query->where(function (Builder $query) use ($audience): void {
            $query->where('role', $audience);
            if (config('notifications.legacy_device_role_fallback', true)) {
                $query->orWhereNull('role');
            }
        });
    }

    private function logSuppressed(int $count): void
    {
        if ($count > 0) {
            try {
                Log::info('push: devices suppressed', ['count' => $count]);
            } catch (Throwable) {
                // Diagnostics must not prevent an otherwise valid delivery.
            }
        }
    }
}
