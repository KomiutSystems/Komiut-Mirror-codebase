<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Dashboard\Saccos;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\BusFare;
use App\Models\BusFareChange;
use App\Models\Place;
use App\Models\Route;
use App\Models\Vehicle;
use App\Services\Fares\BusFares;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * @group Sacco fares — what the crews charge
 *
 * Crews set their own bus's fares from the driver app (DriverFaresController).
 * There is no cap, so the SACCO sees every crew price in force, every change
 * and who made it, and can put a bus back on the SACCO's fare.
 */
class SaccoBusFaresController extends Controller
{
    use ResolvesTenant;

    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * Crew fares in force
     *
     * @authenticated
     *
     * @queryParam vehicle_id integer Only this bus. Example: 810
     */
    public function index(Request $request): JsonResponse
    {
        $saccoId = $this->resolveSaccoId($request);
        if ($saccoId === null) {
            return $this->foreignSaccoDenied();
        }

        $page = BusFare::query()
            ->whereIn('vehicle_id', $this->fleet($saccoId))
            ->when($request->filled('vehicle_id'), fn ($q) => $q->where('vehicle_id', (int) $request->vehicle_id))
            ->orderByDesc('updated_at')
            ->paginate(100);

        $names = $this->names(collect($page->items()));

        return response()->json(['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'fares' => collect($page->items())->map(fn (BusFare $f) => [
            'vehicle' => $names['vehicles'][$f->vehicle_id] ?? ['id' => (int) $f->vehicle_id, 'plate' => null],
            'route' => ['id' => (int) $f->route_id, 'name' => $names['routes'][$f->route_id] ?? null],
            'from' => ['id' => (int) $f->from_place_id, 'name' => $names['places'][$f->from_place_id] ?? null],
            'to' => ['id' => (int) $f->to_place_id, 'name' => $names['places'][$f->to_place_id] ?? null],
            'amount' => (float) $f->amount,
            'set_by' => $f->set_by === null ? null : (int) $f->set_by,
            'set_at' => $f->updated_at?->toIso8601String(),
        ])->values()]);
    }

    /**
     * Every crew fare change
     *
     * Newest first. new_amount null is a reset; old_amount null is a first price.
     *
     * @authenticated
     *
     * @queryParam vehicle_id integer Only this bus. Example: 810
     * @queryParam route_id integer Only this route. Example: 2007
     * @queryParam page integer Example: 1
     */
    public function changes(Request $request): JsonResponse
    {
        $saccoId = $this->resolveSaccoId($request);
        if ($saccoId === null) {
            return $this->foreignSaccoDenied();
        }

        $page = BusFareChange::query()
            ->with('user:id,firstname,lastname,phone')
            ->where('sacco_id', $saccoId)
            ->when($request->filled('vehicle_id'), fn ($q) => $q->where('vehicle_id', (int) $request->vehicle_id))
            ->when($request->filled('route_id'), fn ($q) => $q->where('route_id', (int) $request->route_id))
            ->orderByDesc('id')
            ->paginate(50);

        $names = $this->names(collect($page->items()));

        return response()->json([
            'changes' => collect($page->items())->map(fn (BusFareChange $c) => [
                'id' => (int) $c->id,
                'vehicle' => $names['vehicles'][$c->vehicle_id] ?? ['id' => (int) $c->vehicle_id, 'plate' => null],
                'route' => ['id' => (int) $c->route_id, 'name' => $names['routes'][$c->route_id] ?? null],
                'from' => ['id' => (int) $c->from_place_id, 'name' => $names['places'][$c->from_place_id] ?? null],
                'to' => ['id' => (int) $c->to_place_id, 'name' => $names['places'][$c->to_place_id] ?? null],
                'old_amount' => $c->old_amount,
                'new_amount' => $c->new_amount,
                'by' => $c->user === null ? null : [
                    'id' => (int) $c->user->id,
                    'name' => trim($c->user->firstname.' '.$c->user->lastname),
                    'phone' => $c->user->phone,
                ],
                'at' => $c->created_at?->toIso8601String(),
            ])->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * Put a bus back on the SACCO's fare
     *
     * @authenticated
     *
     * @bodyParam vehicle_id integer required Example: 810
     * @bodyParam route_id integer Only this route; omit for every route. Example: 2007
     * @bodyParam from_id integer Only this leg (with to_id). Example: 1982
     * @bodyParam to_id integer Example: 1981
     */
    public function reset(Request $request): JsonResponse
    {
        $saccoId = $this->resolveSaccoId($request);
        if ($saccoId === null) {
            return $this->foreignSaccoDenied();
        }

        $v = Validator::make($request->all(), [
            'vehicle_id' => 'required|integer|min:1',
            'route_id' => 'nullable|integer|min:1|required_with:from_id',
            'from_id' => 'nullable|integer|min:1|required_with:to_id',
            'to_id' => 'nullable|integer|min:1|required_with:from_id',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $vehicleId = (int) $request->vehicle_id;
        if (! in_array($vehicleId, $this->fleet($saccoId), true)) {
            return response()->json(['error' => 'That bus is not in your SACCO.'], 404);
        }

        $routes = $request->filled('route_id')
            ? [(int) $request->route_id]
            : BusFare::query()->where('vehicle_id', $vehicleId)->distinct()->pluck('route_id')->map(fn ($id) => (int) $id)->all();

        $count = 0;
        foreach ($routes as $routeId) {
            $count += BusFares::reset(
                $vehicleId, $saccoId, $routeId,
                $request->filled('from_id') ? (int) $request->from_id : null,
                $request->filled('to_id') ? (int) $request->to_id : null,
                (int) auth()->id(),
            );
        }

        return response()->json(['reset' => $count]);
    }

    /** @return list<int> */
    private function fleet(int $saccoId): array
    {
        return Vehicle::withoutGlobalScopes()->where('sacco_id', $saccoId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  Collection<int, BusFare|BusFareChange>  $rows
     * @return array{vehicles: array<int, array{id: int, plate: ?string}>, routes: array<int, string>, places: array<int, string>}
     */
    private function names($rows): array
    {
        $places = $rows->flatMap(fn ($r) => [$r->from_place_id, $r->to_place_id])->unique()->all();

        return [
            'vehicles' => Vehicle::withoutGlobalScopes()->whereIn('id', $rows->pluck('vehicle_id')->unique())->get(['id', 'plate'])
                ->mapWithKeys(fn ($v) => [(int) $v->id => ['id' => (int) $v->id, 'plate' => $v->plate]])->all(),
            'routes' => Route::withoutGlobalScopes()->whereIn('id', $rows->pluck('route_id')->unique())->pluck('name', 'id')->all(),
            'places' => Place::query()->whereIn('id', $places)->pluck('name', 'id')->all(),
        ];
    }
}
