<?php

declare(strict_types=1);

use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRider;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\RiderLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// One boda money action in its own process and connection, optionally paused
// right after its ledger insert (still inside the transaction and its locks).
try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config($input['config']);
    DB::purge('pgsql');
    Bus::fake();
    // Only broadcasts: a bare fake would also swallow the hooks that stamp brand.
    Event::fake([BodaRideOffered::class, BodaRideUpdated::class, BodaRiderMoved::class]);
    Http::preventStrayRequests();
    Context::add('brand', 'testing');
    DB::statement("SET lock_timeout = '15s'");
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    $write = static function (string $suffix, array $data) use ($input): void {
        $path = $input['directory'].'/'.$input['name'].'.'.$suffix;
        file_put_contents($path.'.tmp', json_encode($data, JSON_THROW_ON_ERROR));
        rename($path.'.tmp', $path);
    };
    $held = false;
    DB::listen(static function (QueryExecuted $query) use ($input, $write, $pid, &$held): void {
        if ($held || ! $input['hold'] || ! str_starts_with(strtolower($query->sql), 'insert into "boda_rider_ledger"')) {
            return;
        }
        $held = true;
        $write('held', ['pid' => $pid, 'transaction_level' => DB::transactionLevel()]);
        $deadline = microtime(true) + 20;
        while (! is_file($input['directory'].'/'.$input['name'].'.release')) {
            clearstatcache();
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Boda race barrier timed out.');
            }
            usleep(10000);
        }
    });
    $write('started', ['pid' => $pid]);

    $result = match ($input['action']) {
        'adjust' => ['entry' => app(RiderLedger::class)->recordAdjustment((int) $input['rider_id'], (float) $input['amount'], 'race hand-in')->id],
        'complete_system' => (function () use ($input): array {
            $r = app(Dispatcher::class)->completeBySystem(BodaRide::findOrFail($input['ride_id']));

            return ['ok' => $r->ok, 'status' => $r->status];
        })(),
        'complete_rider' => (function () use ($input): array {
            $r = app(Dispatcher::class)->complete(BodaRide::findOrFail($input['ride_id']), BodaRider::findOrFail($input['rider_id']));

            return ['ok' => $r->ok, 'status' => $r->status, 'ride_status' => $r->body['ride']['status'] ?? null];
        })(),
    };
    $result += ['pid' => $pid, 'transaction_level_at_exit' => DB::transactionLevel()];
    $write('done', $result);
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    exit(1);
}
