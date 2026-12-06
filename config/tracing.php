<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('TRACING_ENABLED', false),
    'buffer_max' => max(1, (int) env('TRACING_BUFFER_MAX', 20000)),
];
