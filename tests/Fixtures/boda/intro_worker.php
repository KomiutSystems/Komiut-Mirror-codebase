<?php

declare(strict_types=1);

use App\Http\Controllers\APIs\Boda\RiderController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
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
    Http::preventStrayRequests();
    Bus::fake();
    Context::add('brand', 'testing');
    Carbon::setTestNow(Carbon::parse($input['clock']));
    Auth::setUser(User::findOrFail($input['user_id']));
    $level = DB::transactionLevel();
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;

    $paused = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($input, &$paused): void {
        if (! $input['hold'] || $paused || ! str_starts_with(strtolower($sql), 'update ')
            || ! str_contains($sql, 'boda_riders') || ! str_contains($sql, 'intro_seen_at')) {
            return;
        }
        $paused = true;
        file_put_contents($input['directory'].'/'.$input['worker'].'.entered', 'before update');
        $deadline = microtime(true) + 30;
        while (! is_file($input['directory'].'/'.$input['worker'].'.release')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Intro database barrier timed out.');
            }
            usleep(10000);
            clearstatcache();
        }
    });

    if ($input['action'] === 'ack') {
        $response = $app->make(RiderController::class)->introSeen();
        $result = ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    } elseif ($input['action'] === 'backfill') {
        $status = Artisan::call('boda:backfill-intro', [
            '--brand' => 'testing', '--approved-before' => '2026-12-03T00:00:00Z', '--chunk' => '2', '--write' => true,
        ]);
        $result = ['status' => $status, 'output' => Artisan::output()];
    } else {
        throw new InvalidArgumentException('Unknown fixture action.');
    }
    echo json_encode($result + ['transaction_level_before' => $level, 'pid' => $pid], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
}
