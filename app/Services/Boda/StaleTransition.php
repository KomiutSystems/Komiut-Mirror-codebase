<?php

declare(strict_types=1);

namespace App\Services\Boda;

use RuntimeException;

/** Thrown inside a boda transaction to roll it back when a guarded update matched nothing. */
final class StaleTransition extends RuntimeException {}
