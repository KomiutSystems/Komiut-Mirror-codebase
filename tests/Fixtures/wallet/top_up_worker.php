<?php

declare(strict_types=1);

use App\Models\Mpesa;
use App\Services\Wallet\WalletTopUpService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 3).'/vendor/autoload.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config($input['config']);
    DB::purge('pgsql');
    Bus::fake();
    Context::add('brand', 'testing');
    Http::preventStrayRequests();
    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '25s'");
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    $entryLevel = DB::transactionLevel();
    $write = static function (string $suffix, array $data) use ($input): void {
        $path = $input['directory'].'/'.$input['name'].'.'.$suffix;
        file_put_contents($path.'.tmp', json_encode($data, JSON_THROW_ON_ERROR));
        rename($path.'.tmp', $path);
    };
    $hold = static function () use ($input, $pid, $write): void {
        $write('held', ['pid' => $pid, 'transaction_level' => DB::transactionLevel()]);
        $deadline = microtime(true) + 20;
        do {
            clearstatcache();
            if (is_file($input['directory'].'/'.$input['name'].'.release')) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Wallet race barrier timed out.');
    };
    $held = false;
    DB::listen(static function (QueryExecuted $query) use ($input, $hold, &$held): void {
        $sql = strtolower($query->sql);
        $matches = match ($input['hold_at']) {
            'attempt_lock' => str_contains($sql, 'from "wallet_top_ups"') && str_contains($sql, 'for update')
                && in_array((string) $input['attempt_id'], array_map('strval', $query->bindings), true),
            'attempt_snapshot' => str_contains($sql, 'from "wallet_top_ups"') && str_contains($sql, '"callback_nonce"')
                && ! str_contains($sql, 'for update') && in_array($input['nonce'], $query->bindings, true),
            'manual_match' => str_contains($sql, 'from "wallet_top_ups"') && str_contains($sql, '"rail_reference" is null')
                && str_contains($sql, '"wallet_transaction_id" is null')
                && in_array((string) $input['wallet_id'], array_map('strval', $query->bindings), true),
            default => false,
        };
        if (! $held && $matches) {
            $held = true;
            $hold();
        }
    });
    $httpLevels = [];
    $queryCalls = 0;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($input, $pid, $write, &$httpLevels, &$queryCalls): void {
        if (($input['crash_before_settlement'] ?? false)
            && str_starts_with(strtolower($sql), 'update "wallet_top_ups"')
            && str_contains($sql, '"wallet_transaction_id"')
            && in_array('completed', $bindings, true)) {
            $write('before_settlement', [
                'pid' => $pid, 'transaction_level' => DB::transactionLevel(),
                'http_transaction_levels' => $httpLevels, 'query_calls' => $queryCalls,
            ]);
            // Real process death bypasses catch/finally. PostgreSQL rolls back only
            // the transaction still open; the old separate wallet commit survives.
            exit(73);
        }
    });
    Http::fake([
        'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => static function () use (&$httpLevels) {
            $httpLevels[] = DB::transactionLevel();
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException('OAuth attempted inside settlement transaction.');
            }

            return Http::response(['access_token' => 'offline-race-token', 'expires_in' => 3599]);
        },
        'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => static function ($request) use ($input, $hold, &$httpLevels, &$queryCalls) {
            $httpLevels[] = DB::transactionLevel();
            $queryCalls++;
            if (DB::transactionLevel() !== 0 || $request['CheckoutRequestID'] !== $input['checkout']) {
                throw new RuntimeException('Unexpected verification scope or active settlement transaction.');
            }
            if ($input['hold_at'] === 'provider') {
                $hold();
            }

            return Http::response(['ResultCode' => $input['action'] === 'recovery_denied' ? '1032' : '0', 'ResultDesc' => 'Offline test verdict']);
        },
    ]);
    $write('started', ['pid' => $pid, 'transaction_level' => $entryLevel]);
    $service = app(WalletTopUpService::class);
    $entryId = null;
    if (in_array($input['action'], ['recovery', 'recovery_denied'], true)) {
        $recovery = $service->recoverPendingStkAttempts();
        $status = null;
    } elseif ($input['action'] === 'manual') {
        $entry = $service->settleFromConfirmation([
            'BusinessShortCode' => '400200', 'BillRefNumber' => $input['account_no'],
        ], Mpesa::withoutGlobalScopes()->findOrFail($input['payment_id']));
        $entryId = $entry === null ? null : (int) $entry->id;
        $recovery = ['recovered' => null, 'failures' => 0];
        $status = null;
    } else {
        $attempt = $service->applyRailVerdict($input['nonce'], [
            'CheckoutRequestID' => $input['checkout'], 'ResultCode' => $input['action'] === 'callback_denied' ? 1032 : 0,
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'Amount', 'Value' => 500],
                ['Name' => 'MpesaReceiptNumber', 'Value' => $input['receipt']],
                ['Name' => 'TransactionDate', 'Value' => now()->format('YmdHis')],
            ]],
        ]);
        $recovery = ['recovered' => null, 'failures' => 0];
        $status = $attempt?->status->value;
    }
    $result = [
        'pid' => $pid, 'transaction_level_at_entry' => $entryLevel,
        'transaction_level_at_exit' => DB::transactionLevel(),
        'http_transaction_levels' => $httpLevels, 'query_calls' => $queryCalls,
        'status' => $status, 'recovered' => $recovery['recovered'], 'failures' => $recovery['failures'],
        'entry_id' => $entryId,
    ];
    $write('done', $result);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    exit(1);
}
