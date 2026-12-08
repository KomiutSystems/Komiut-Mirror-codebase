<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Brands\BrandRegistry;
use App\Http\Controllers\Controller;
use App\Services\Boda\Safety\TripTrack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Boda — safety
 *
 * The public side of a share link: no token, no brand header. Throttled.
 */
class TripTrackController extends Controller
{
    private const HEADERS = [
        'Cache-Control' => 'no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function __construct(private readonly TripTrack $track) {}

    /**
     * A shared trip
     *
     * Live: the rider's first name, plate and bike, the last position, pickup
     * and drop-off. Once the ride ends (or the link is deleted): ended.
     *
     * @unauthenticated
     *
     * @response 200 {"track": {"status": "live", "ride_status": "accepted", "rider": {"first_name": "Otieno", "plate": "KMCA123A", "bike": {"make": "Honda", "model": "Ace 125", "color": "Red"}}, "position": {"lat": -1.28, "lng": 36.82, "heading": 90, "recorded_at": "2026-12-08T07:00:00+00:00"}, "pickup": {"lat": -1.2864, "lng": 36.825, "address": "Kencom"}, "dropoff": {"lat": -1.2676, "lng": 36.8108, "address": "Westlands"}}}
     * @response 200 {"track": {"status": "ended"}}
     * @response 404 {"error": "That link was not found.", "reason": "not_found"}
     */
    public function show(Request $request, string $token): JsonResponse
    {
        $view = $this->track->view($token, $this->hostBrand($request));

        return $view === null
            ? response()->json(['error' => 'That link was not found.', 'reason' => 'not_found'], 404, self::HEADERS)
            : response()->json(['track' => $view], 200, self::HEADERS);
    }

    /** The /t/{token} page: server-rendered, no script, refreshes itself while live. */
    public function page(Request $request, string $token): Response
    {
        $brand = app(BrandRegistry::class)->resolveByHost($request->getHost());
        $view = $this->track->view($token, $brand?->key);
        $name = $brand?->name ?? ($view !== null ? (string) config('brands.'.$this->track->brandOf($token).'.name', 'Komiut') : 'Komiut');

        return response()->view('boda.track', ['track' => $view, 'brandName' => $name], $view === null ? 404 : 200, self::HEADERS + [
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; base-uri 'none'; form-action 'none'",
        ]);
    }

    private function hostBrand(Request $request): ?string
    {
        return app(BrandRegistry::class)->resolveByHost($request->getHost())?->key;
    }
}
