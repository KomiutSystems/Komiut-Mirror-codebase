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
    // Keep this equal to the routing extract bounds.
    'bbox' => ['min_lng' => 36.60, 'min_lat' => -1.50, 'max_lng' => 37.15, 'max_lat' => -1.05],
    'table_max' => 100,
    'route_cache_seconds' => 600,
];
