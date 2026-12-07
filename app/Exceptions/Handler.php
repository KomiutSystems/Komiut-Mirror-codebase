<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        // A query error's message carries its bindings (phone numbers, nonces, typed accounts) and the
        // driver's DETAIL echoes the values: logged as the SQL with placeholders and the SQLSTATE only.
        $this->reportable(function (QueryException $e) {
            $at = collect($e->getTrace())->first(fn (array $f): bool => str_contains((string) ($f['file'] ?? ''), DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR));
            Log::error('database query failed', [
                'sqlstate' => (string) $e->getCode(),
                'connection' => $e->getConnectionName(),
                'sql' => mb_substr($e->getSql(), 0, 2000),
                'at' => $at !== null ? basename((string) $at['file']).':'.($at['line'] ?? '?') : null,
            ]);

            return false;
        });

        $this->reportable(function (Throwable $e) {
            //
        });
    }
}
