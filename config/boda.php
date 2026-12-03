<?php

declare(strict_types=1);

// Boda ride-hailing. Tariff values are the fallback when a brand has no boda_tariffs row.
return [
    'tariff' => [
        'base_fare' => (float) env('BODA_BASE_FARE', 50),
        'per_km' => (float) env('BODA_PER_KM', 30),
        'per_minute' => (float) env('BODA_PER_MINUTE', 3),
        'minimum_fare' => (float) env('BODA_MINIMUM_FARE', 100),
        'commission_percent' => (float) env('BODA_COMMISSION_PERCENT', 15),
        'search_radius_km' => (float) env('BODA_SEARCH_RADIUS_KM', 5),
        'offer_seconds' => (int) env('BODA_OFFER_SECONDS', 20),
    ],

    // A rider's fix older than this is not matched.
    'fresh_seconds' => (int) env('BODA_FRESH_SECONDS', 30),

    // How long a requested ride searches before it ends as no_rider.
    'search_minutes' => (int) env('BODA_SEARCH_MINUTES', 3),

    // Straight line x this ~= road distance (until OSRM).
    'road_factor' => 1.35,

    // Nairobi boda average, km/h.
    'avg_kmh' => 22,

    // boda:sweep marks a rider offline after this long without a ping.
    'offline_after_seconds' => (int) env('BODA_OFFLINE_AFTER_SECONDS', 120),

    // boda:sweep cancels an accepted/arrived ride untouched this long.
    'abandon_minutes' => (int) env('BODA_ABANDON_MINUTES', 60),

    // boda:sweep cancels an in_progress ride started this long ago (the rider never completed it).
    'stale_trip_hours' => (int) env('BODA_STALE_TRIP_HOURS', 12),

    // Riders considered per offer round.
    'max_candidates' => 5,

    'currency' => 'KES',
];
