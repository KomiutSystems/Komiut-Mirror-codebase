<?php

declare(strict_types=1);

return [
    'driver' => env('ROUTING_DRIVER', 'estimate'),
    'url' => env('ROUTING_URL'),
    'connect_timeout' => (float) env('ROUTING_CONNECT_TIMEOUT', 0.2),
    'timeout' => (float) env('ROUTING_TIMEOUT', 0.5),
    'match_timeout' => (float) env('ROUTING_MATCH_TIMEOUT', 5),
    'state' => env('ROUTING_STATE', 'redis'),
    'breaker' => ['failures' => 3, 'window_seconds' => 30, 'open_seconds' => 30, 'probe_seconds' => 5],
    'max_snap_m' => (int) env('ROUTING_MAX_SNAP_M', 200),
    // Kenya (the routed extract); outside it the straight line is priced without asking OSRM.
    'bbox' => ['min_lng' => 33.85, 'min_lat' => -4.80, 'max_lng' => 41.95, 'max_lat' => 5.50],
    'table_max' => 100,
    'route_cache_seconds' => 600,
];
