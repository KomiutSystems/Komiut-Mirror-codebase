<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Notifications;

use App\Http\Controllers\Controller;
use App\Models\FirebaseToken;
use App\Services\Notifications\DeviceRegistrations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Notifications
 *
 * Push-device registration. The app registers its FCM token on sign-in and
 * removes it on sign-out; a user may have several devices.
 */
class DeviceController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * Register this device for push
     *
     * Upsert by token: if the token already exists (e.g. a phone handed to
     * another account) it is re-assigned to the current user, matching the C#
     * device-handoff behaviour. Idempotent.
     *
     * @authenticated
     *
     * @bodyParam token string required The FCM registration token. Example: fabc123...
     * @bodyParam platform string The device platform. Example: ANDROID
     * @bodyParam role string passenger or rider; rider requires an owned rider profile. Example: rider
     * @bodyParam device_id string Optional install identifier also sent to logout. Example: handset-1
     *
     * @response 200 {"success": true}
     */
    public function register(Request $request, DeviceRegistrations $devices): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'token' => 'required|string|max:255',
            'platform' => 'nullable|string|max:20',
            // The language this phone shows, so its pushes can match it. Crew
            // may switch at any time, which is why this stays an upsert by
            // token rather than a separate call.
            'locale' => 'nullable|string|in:en,sw',
            'role' => 'sometimes|nullable|string|in:passenger,rider',
            'device_id' => 'sometimes|nullable|string|max:255',
        ])->validate();

        $devices->register($request->user(), $data['token'], array_replace($data, [
            'platform' => $data['platform'] ?? null,
            'locale' => $data['locale'] ?? 'en',
        ]));

        return response()->json(['success' => true]);
    }

    /**
     * Unregister this device
     *
     * Removes the token only if it belongs to the caller — a token you don't own
     * is silently a no-op success (don't reveal another account's device).
     *
     * @authenticated
     *
     * @response 200 {"success": true}
     */
    public function unregister(Request $request, string $token): JsonResponse
    {
        FirebaseToken::where('firebase_token', $token)
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['success' => true]);
    }
}
