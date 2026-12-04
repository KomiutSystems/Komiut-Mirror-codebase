<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Support\RedisCommandError;

/** Redis answered with an error reply. */
final class PresenceRedisError extends RedisCommandError {}
