<?php

declare(strict_types=1);

use App\Events\Boda\BodaRideOffered;
use App\Events\Boda\BodaRiderMoved;
use App\Events\Boda\BodaRideUpdated;
use App\Models\Boda\BodaRide;
use App\Models\Boda\BodaRideOffer;
use App\Models\Boda\BodaRider;
use App\Services\Boda\Dispatcher;
use App\Services\Boda\DispatchResult;
use App\Services\Boda\Presence;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

require __DIR__.'/../../../vendor/autoload.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $app = require __DIR__.'/../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config($input['config']);
    DB::purge('pgsql');
    Bus::fake();
    Notification::fake();
    Event::fake([BodaRideOffered::class, BodaRideUpdated::class, BodaRiderMoved::class]);
    Http::preventStrayRequests();
    Context::add('brand', $input['brand']);
    DB::statement("SET lock_timeout = '12s'");
    DB::statement("SET statement_timeout = '25s'");
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    $level = DB::transactionLevel();
    $awaitRelease = function (string $boundary) use ($input, $pid): void {
        file_put_contents($input['directory'].'/'.$input['worker'].'.'.$boundary, (string) $pid);
        $deadline = microtime(true) + 20;
        while (! is_file($input['directory'].'/'.$input['worker'].'.release')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for lifecycle release.');
            }
            usleep(10000);
            clearstatcache();
        }
    };
    $held = false;
    DB::listen(function (QueryExecuted $query) use ($input, $awaitRelease, &$held): void {
        $sql = strtolower($query->sql);
        $matches = match ($input['hold_at']) {
            'candidate' => str_contains($sql, 'from "boda_rider_presence" as "p"'),
            'presence' => str_contains($sql, 'boda_rider_presence') && str_contains($sql, 'for share'),
            'withdrawal' => str_starts_with($sql, 'update "boda_ride_offers"') && in_array('withdrawn', $query->bindings, true),
            default => false,
        };
        if ($held || ! $matches) {
            return;
        }
        $held = true;
        $awaitRelease('held');
    });
    $dispatcher = app(Dispatcher::class);
    $rider = BodaRider::findOrFail($input['rider_id']);
    $ride = BodaRide::findOrFail($input['ride_id']);
    if ($input['hold_at'] === 'before_action') {
        $awaitRelease('ready');
    }
    file_put_contents($input['directory'].'/'.$input['worker'].'.entered', (string) $pid);
    $result = match ($input['action']) {
        'accept' => $dispatcher->accept($rider, BodaRideOffer::findOrFail($input['offer_id'])),
        'offer' => $dispatcher->offerNext($ride),
        'cancel_passenger' => $dispatcher->cancelByPassenger($ride),
        'cancel_system' => $dispatcher->cancelBySystem($ride, 'test_system'),
        'sweep' => $dispatcher->sweep(),
        'offline' => (function () use ($rider, $dispatcher): null {
            app(Presence::class)->goOffline($rider);
            $dispatcher->withdrawForRider($rider, 'rider_offline');

            return null;
        })(),
        'withdraw' => (function () use ($rider, $dispatcher, $input): null {
            $dispatcher->withdrawForRider($rider, $input['reason']);

            return null;
        })(),
        default => throw new InvalidArgumentException('Unknown lifecycle action.'),
    };
    echo json_encode([
        'pid' => $pid, 'transaction_level_at_entry' => $level,
        'status' => $result instanceof DispatchResult ? $result->status : null,
        'reason' => $result instanceof DispatchResult ? $result->reason() : null,
        'offer_id' => $result instanceof BodaRideOffer ? (int) $result->id : null,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage());
    exit(1);
}
