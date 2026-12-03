<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Driver;

use App\Enums\UserType;
use App\Http\Controllers\Concerns\ResolvesDriverVehicle;
use App\Http\Controllers\Controller;
use App\Models\RouteStage;
use App\Models\SaccoRoute;
use App\Models\Vehicle;
use App\Services\Fares\BusFares;
use App\Services\Fares\FareResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Driver — fares for my bus
 *
 * The crew price their own bus (decided 2026-12-03): they are on the road and
 * know when the fare moves -- December, rain, a match. A price set here is
 * this bus's, on this route, until the crew or the SACCO resets it. Setting
 * the whole-route fare scales every shorter leg by the same proportion; any
 * single leg can be priced on its own as well. There is no cap: every change
 * is logged (bus_fare_changes), and the SACCO sees and can undo it.
 *
 * Crew only -- a driver or conductor on an open assignment. An investor holds
 * assignments too, but owning a bus is not working on it.
 */
class DriverFaresController extends Controller
{
    use ResolvesDriverVehicle;

    /** A sanity bound on a typed number, not a price cap. */
    private const MAX_AMOUNT = 100000;

    public function __construct(private readonly FareResolver $fares)
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * This bus's fares on one route
     *
     * Every forward leg of the route: the SACCO's price (`usual`), the crew's
     * own price for that leg if set (`crew`), and what a passenger is charged
     * now (`amount`, the same number booking uses).
     *
     * @authenticated
     *
     * @queryParam route_id integer required One of this bus's SACCO routes. Example: 2007
     */
    public function index(Request $request): JsonResponse
    {
        [$vehicle, $error] = $this->crewBus();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), ['route_id' => 'required|integer|min:1']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $stops = $this->stops($vehicle, (int) $request->route_id);
        if ($stops === null) {
            return $this->notYourRoute();
        }

        return response()->json($this->sheet($vehicle, (int) $request->route_id, $stops));
    }

    /**
     * Set a fare on this bus
     *
     * Without from_id/to_id this is the whole-route fare, and every leg the
     * crew has not priced on its own moves by the same proportion. With them,
     * just that leg.
     *
     * @authenticated
     *
     * @bodyParam route_id integer required Example: 2007
     * @bodyParam amount number required The new fare in KES. Example: 200
     * @bodyParam from_id integer A pickup stop on the route. Give with to_id. Example: 1982
     * @bodyParam to_id integer A later stop on the route. Example: 1981
     */
    public function update(Request $request): JsonResponse
    {
        [$vehicle, $error] = $this->crewBus();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), [
            'route_id' => 'required|integer|min:1',
            'amount' => 'required|integer|min:1|max:'.self::MAX_AMOUNT,
            'from_id' => 'nullable|integer|min:1|required_with:to_id',
            'to_id' => 'nullable|integer|min:1|required_with:from_id',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $routeId = (int) $request->route_id;
        $stops = $this->stops($vehicle, $routeId);
        if ($stops === null) {
            return $this->notYourRoute();
        }

        $leg = $this->leg((int) $vehicle->sacco_id, $routeId, $stops, $request);
        if ($leg === null) {
            return response()->json(['error' => 'Pick two stops on this route, the pickup before the drop-off.'], 422);
        }

        BusFares::set((int) $vehicle->id, $vehicle->sacco_id === null ? null : (int) $vehicle->sacco_id, $routeId, $leg[0], $leg[1], (float) (int) $request->amount, (int) auth()->id());

        return response()->json($this->sheet($vehicle, $routeId, $stops));
    }

    /**
     * Go back to the SACCO's fare
     *
     * Without from_id/to_id every crew price on this route is cleared; with
     * them, just that leg.
     *
     * @authenticated
     *
     * @bodyParam route_id integer required Example: 2007
     * @bodyParam from_id integer Example: 1982
     * @bodyParam to_id integer Example: 1981
     */
    public function destroy(Request $request): JsonResponse
    {
        [$vehicle, $error] = $this->crewBus();
        if ($error !== null) {
            return $error;
        }

        $v = Validator::make($request->all(), [
            'route_id' => 'required|integer|min:1',
            'from_id' => 'nullable|integer|min:1|required_with:to_id',
            'to_id' => 'nullable|integer|min:1|required_with:from_id',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $routeId = (int) $request->route_id;
        $stops = $this->stops($vehicle, $routeId);
        if ($stops === null) {
            return $this->notYourRoute();
        }

        BusFares::reset(
            (int) $vehicle->id,
            $vehicle->sacco_id === null ? null : (int) $vehicle->sacco_id,
            $routeId,
            $request->filled('from_id') ? (int) $request->from_id : null,
            $request->filled('to_id') ? (int) $request->to_id : null,
            (int) auth()->id(),
        );

        return response()->json($this->sheet($vehicle, $routeId, $stops));
    }

    /** @return array{0: ?Vehicle, 1: ?JsonResponse} */
    private function crewBus(): array
    {
        $type = auth()->user()?->type;
        $isCrew = $type === UserType::Driver || $type === UserType::Driver->value;
        if (! $isCrew) {
            return [null, response()->json(['error' => 'Only the crew working this bus can change its fares.'], 403)];
        }

        $vehicle = $this->vehicle();

        return $vehicle === null ? [null, $this->noAssignment()] : [$vehicle, null];
    }

    /**
     * The route's stops in travel order, or null when it is not one of this
     * bus's SACCO's live routes.
     *
     * @return list<array{id: int, name: string}>|null
     */
    private function stops(Vehicle $vehicle, int $routeId): ?array
    {
        $ours = SaccoRoute::withoutGlobalScopes()
            ->where('sacco_id', $vehicle->sacco_id)
            ->where('route_id', $routeId)
            ->where('status', true)
            ->exists();
        if (! $ours) {
            return null;
        }

        return RouteStage::query()
            ->where('route_id', $routeId)
            ->join('places', 'places.id', '=', 'route_stages.place_id')
            ->orderBy('route_stages.distance')
            ->get(['places.id', 'places.name'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'name' => (string) $p->name])
            ->unique('id')->values()->all();
    }

    /**
     * The leg named in the request, or the route's own ends.
     *
     * @param  list<array{id: int, name: string}>  $stops
     * @return array{0: int, 1: int}|null
     */
    private function leg(int $saccoId, int $routeId, array $stops, Request $request): ?array
    {
        $order = array_flip(array_column($stops, 'id'));
        if (count($stops) < 2) {
            return null;
        }
        if (! $request->filled('from_id')) {
            return $this->ends($saccoId, $routeId);
        }

        $from = (int) $request->from_id;
        $to = (int) $request->to_id;

        return isset($order[$from], $order[$to]) && $order[$from] < $order[$to] ? [$from, $to] : null;
    }

    /** @param  list<array{id: int, name: string}>  $stops */
    private function sheet(Vehicle $vehicle, int $routeId, array $stops): array
    {
        $crew = BusFares::forBus((int) $vehicle->id, $routeId);
        $saccoId = (int) $vehicle->sacco_id;
        $legs = [];
        $n = count($stops);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $from = $stops[$i]['id'];
                $to = $stops[$j]['id'];
                $q = $this->fares->quoteForBus((int) $vehicle->id, $saccoId, $routeId, $from, $to, null, $crew);
                $legs[] = [
                    'from' => $stops[$i], 'to' => $stops[$j],
                    'amount' => $q['amount'],
                    'usual' => $q['usual'],
                    'crew' => $crew[$from.':'.$to]['amount'] ?? null,
                    'source' => $q['source'],
                ];
            }
        }

        $ends = $this->ends($saccoId, $routeId);
        $whole = $ends === null ? null : $this->fares->quoteForBus((int) $vehicle->id, $saccoId, $routeId, $ends[0], $ends[1], null, $crew);

        return [
            'vehicle' => ['id' => (int) $vehicle->id, 'plate' => $vehicle->plate],
            'route_id' => $routeId,
            'whole_route' => $whole === null ? null : [
                'amount' => $whole['amount'],
                'usual' => $whole['usual'],
                'set_by_crew' => in_array($whole['source'], ['crew', 'crew_scaled'], true),
                'set_at' => $whole['set_at'],
            ],
            'stops' => $stops,
            'legs' => $legs,
        ];
    }

    /**
     * The route's own two ends: the leg whose crew price is the whole-route
     * fare that FareResolver::quoteForBus() scales by.
     *
     * @return array{0: int, 1: int}|null
     */
    private function ends(int $saccoId, int $routeId): ?array
    {
        // The same ends quoteForBus() scales on, so the row written here is
        // the one it reads.
        $ends = $this->fares->bundle($saccoId, $routeId)['endpoints'];

        return $ends['from'] === null || $ends['to'] === null ? null : [$ends['from'], $ends['to']];
    }

    private function notYourRoute(): JsonResponse
    {
        return response()->json(['error' => 'That is not one of your SACCO\'s routes.'], 404);
    }
}
