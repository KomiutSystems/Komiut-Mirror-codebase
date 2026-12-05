<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Brands\BrandRegistry;
use App\Enums\Boda\RideClass;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaTariffChange;
use App\Models\User;
use App\Services\Boda\Tariffs;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Super — boda tariff
 *
 * One brand's boda pricing. With no row the config defaults apply (`custom:
 * false`). Every edit is logged in boda_tariff_changes and audited. A change
 * prices the next quote; rides already requested keep their fare.
 */
class TariffController extends Controller
{
    public function __construct(private readonly Tariffs $tariffs) {}

    /**
     * The tariff
     *
     * @authenticated
     *
     * @queryParam class string Only boda for now. Example: boda
     * @queryParam brand string Defaults to the console's brand. Example: komiut
     *
     * @response {"brand": "komiut", "class": "boda", "custom": true, "tariff": {"base_fare": 50.0, "per_km": 30.0, "per_minute": 3.0, "minimum_fare": 100.0, "commission_percent": 15.0, "commission_daily_cap": 200.0, "search_radius_km": 5.0, "offer_seconds": 20}, "changes": [{"id": 1, "before": null, "after": {"base_fare": 50.0}, "user": {"id": 1, "name": "Ops Admin"}, "created_at": "2026-12-03T10:00:00+00:00"}]}
     */
    public function show(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), $this->scopeRules());
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        [$brand, $class] = $this->scope($request);

        return response()->json($this->payload($brand, $class));
    }

    /**
     * Change the tariff
     *
     * Send only the fields that change; the rest keep their value.
     *
     * @authenticated
     *
     * @bodyParam class string Example: boda
     * @bodyParam brand string Defaults to the console's brand. Example: komiut
     * @bodyParam base_fare number KES. Example: 60
     * @bodyParam per_km number KES per road km. Example: 32
     * @bodyParam per_minute number KES per minute. Example: 3
     * @bodyParam minimum_fare number KES. Example: 120
     * @bodyParam commission_percent number 0 to 50. Example: 15
     * @bodyParam commission_daily_cap integer Whole KES per rider per Nairobi day, once the cap is switched on. Example: 200
     * @bodyParam search_radius_km number 0.5 to 30. Example: 5
     * @bodyParam offer_seconds integer 10 to 60. Example: 20
     *
     * @response {"brand": "komiut", "class": "boda", "custom": true, "tariff": {"base_fare": 60.0, "per_km": 32.0, "per_minute": 3.0, "minimum_fare": 120.0, "commission_percent": 15.0, "commission_daily_cap": 200.0, "search_radius_km": 5.0, "offer_seconds": 20}, "changes": []}
     * @response 400 {"errors": {"commission_percent": ["The commission percent field must not be greater than 50."]}}
     */
    public function update(Request $request): JsonResponse
    {
        $money = ['sometimes', 'required', 'numeric', 'min:0', 'max:100000'];
        $v = Validator::make($request->all(), $this->scopeRules() + [
            'base_fare' => $money,
            'per_km' => $money,
            'per_minute' => $money,
            'minimum_fare' => $money,
            'commission_percent' => ['sometimes', 'required', 'numeric', 'min:0', 'max:50'],
            'commission_daily_cap' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000'],
            'search_radius_km' => ['sometimes', 'required', 'numeric', 'min:0.5', 'max:30'],
            'offer_seconds' => ['sometimes', 'required', 'integer', 'min:10', 'max:60'],
        ]);
        $v->after(function ($validator) use ($request): void {
            if (array_intersect(Tariffs::FIELDS, array_keys($request->all())) === []) {
                $validator->errors()->add('tariff', 'Send at least one of: '.implode(', ', Tariffs::FIELDS).'.');
            }
        });
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        [$brand, $class] = $this->scope($request);
        $values = array_map(
            fn ($x): float => round((float) $x, 2),
            array_intersect_key($v->validated(), array_flip(Tariffs::FIELDS)),
        );
        $before = $this->tariffs->for($brand, $class);
        /** @var User|null $by */
        $by = $request->user();

        DB::transaction(function () use ($brand, $class, $values, $by, $before): void {
            $after = $this->tariffs->update($brand, $class, $values, $by);
            AuditLogger::record(
                'boda.tariff.updated',
                ['class' => $class->value, 'before' => $before, 'after' => $after],
                subject: ['type' => 'boda_tariff', 'id' => $brand.':'.$class->value],
                brand: $brand,
            );
        });

        return response()->json($this->payload($brand, $class));
    }

    /** @return array<string, mixed> */
    private function scopeRules(): array
    {
        return [
            'class' => ['nullable', Rule::in(array_column(RideClass::cases(), 'value'))],
            'brand' => ['nullable', 'string', Rule::in(array_keys(app(BrandRegistry::class)->all()))],
        ];
    }

    /** @return array{0: string, 1: RideClass} */
    private function scope(Request $request): array
    {
        $brand = $request->filled('brand') ? (string) $request->input('brand') : (string) Context::get('brand');
        $class = RideClass::from((string) ($request->input('class') ?: RideClass::Boda->value));

        return [$brand, $class];
    }

    /** @return array<string, mixed> */
    private function payload(string $brand, RideClass $class): array
    {
        $changes = BodaTariffChange::where('brand', $brand)->where('class', $class->value)
            ->orderByDesc('id')->limit(20)->get();
        $users = BodaAdminView::users($changes->pluck('user_id')->all());

        return [
            'brand' => $brand,
            'class' => $class->value,
            'custom' => $this->tariffs->isCustom($brand, $class),
            'tariff' => $this->tariffs->for($brand, $class),
            'changes' => $changes->map(fn (BodaTariffChange $c): array => [
                'id' => (int) $c->id,
                'before' => $c->before,
                'after' => $c->after,
                'user' => $c->user_id === null ? null : [
                    'id' => (int) $c->user_id,
                    'name' => isset($users[$c->user_id]) ? (trim(($users[$c->user_id]->firstname ?? '').' '.($users[$c->user_id]->lastname ?? '')) ?: null) : null,
                ],
                'created_at' => BodaAdminView::time($c->created_at),
            ])->values(),
        ];
    }
}
