<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Http\Controllers\Controller;
use App\Models\Boda\BodaApplication;
use App\Models\Boda\BodaKycView;
use App\Models\User;
use App\Services\Boda\Onboarding\PhotoStore;
use App\Services\Platform\AuditLogger;
use App\Support\PlatformConsole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/boda-kyc/{application}/{key}: one KYC photo for a staff <img>. No
 * bearer token or brand header, so the relative signature (minted per staff
 * member, 5 minutes) is the credential; the staff member's permission is
 * re-checked on every view, and every view is logged.
 */
class ApplicationsImageController extends Controller
{
    public const PERMISSION = 'Review Boda';

    public function __construct(private readonly PhotoStore $photos) {}

    public function show(Request $request, string $application, string $key): Response
    {
        // Signature first: nothing about the application is revealed to an unsigned caller.
        if (! $request->hasValidRelativeSignature()) {
            return $this->forbidden();
        }

        $staff = $this->staff($request->query('staff'));
        if ($staff === null) {
            return $this->forbidden();
        }

        $app = BodaApplication::find($application);
        $item = $app?->item($key);
        $bytes = $item !== null && $item->hasFile() ? $this->photos->read($item) : null;
        if ($app === null || $bytes === null) {
            return response()->json(['error' => 'That image was not found.', 'reason' => 'not_found'], 404);
        }

        DB::transaction(function () use ($request, $staff, $app, $key): void {
            BodaKycView::create([
                'staff_user_id' => (int) $staff->id,
                'application_id' => (string) $app->id,
                'item_key' => $key,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
                'viewed_at' => now(),
            ]);
            AuditLogger::record(
                'boda.kyc.viewed',
                ['item' => $key, 'staff_id' => (int) $staff->id],
                actor: [
                    'type' => 'user',
                    'id' => (string) $staff->id,
                    'label' => trim(($staff->firstname ?? '').' '.($staff->lastname ?? '')) ?: null,
                ],
                subject: ['type' => 'boda_application', 'id' => (string) $app->id],
                brand: $app->brand,
            );
        });

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** The signed staff id, still an active console user holding Review Boda. */
    private function staff(mixed $id): ?User
    {
        if (! is_string($id) || preg_match('/^[1-9]\d{0,18}$/', $id) !== 1) {
            return null;
        }
        $user = User::withoutGlobalScopes()->find((int) $id);
        if ($user === null || $user->trashed() || ! (bool) $user->status || $user->suspended_at !== null) {
            return null;
        }
        if (! PlatformConsole::admits($user) || ! $user->checkPermissionTo(self::PERMISSION)) {
            return null;
        }

        return $user;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['error' => 'This link is not valid.', 'reason' => 'forbidden'], 403);
    }
}
