<?php

declare(strict_types=1);

use App\Models\FirebaseToken;
use App\Models\User;
use App\Services\Notifications\DeviceRegistrations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../../vendor/autoload.php';

try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $app = require __DIR__.'/../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config($input['config']);
    DB::purge('pgsql');
    Bus::fake();
    Http::preventStrayRequests();
    Context::add('brand', 'testing');
    DB::statement("SET lock_timeout = '12s'");
    DB::statement("SET statement_timeout = '25s'");
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    $level = DB::transactionLevel();
    $started = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($input, $pid, &$started): void {
        if (! $started && (str_starts_with(strtolower($sql), 'insert into "firebase_tokens"')
            || str_starts_with(strtolower($sql), 'delete from "firebase_tokens"'))) {
            $started = true;
            file_put_contents($input['directory'].'/'.$input['worker'].'.entered', (string) $pid);
        }
    });
    $held = false;
    DB::listen(function (QueryExecuted $event) use ($input, $pid, &$held): void {
        $boundary = $input['hold_at'] === 'upsert'
            ? str_starts_with(strtolower($event->sql), 'insert into "firebase_tokens"')
            : str_contains($event->sql, 'firebase_tokens') && str_contains($event->sql, 'for update');
        if (! $input['hold'] || $held || ! $boundary) {
            return;
        }
        $held = true;
        file_put_contents($input['directory'].'/'.$input['worker'].'.locked', (string) $pid);
        $deadline = microtime(true) + 20;
        while (! is_file($input['directory'].'/'.$input['worker'].'.release')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for claim release.');
            }
            usleep(10000);
            clearstatcache();
        }
    });

    if ($input['action'] === 'delete') {
        $removed = FirebaseToken::where('firebase_token', $input['token'])->where('user_id', $input['user_id'])->delete();
        echo json_encode(['pid' => $pid, 'transaction_level_at_entry' => $level, 'removed' => $removed], JSON_THROW_ON_ERROR);
        exit(0);
    }
    $row = $app->make(DeviceRegistrations::class)->register(
        User::findOrFail($input['user_id']), $input['token'], $input['attributes']
    );
    echo json_encode([
        'pid' => $pid, 'transaction_level_at_entry' => $level,
        'id' => $row->id, 'user_id' => (int) $row->user_id, 'role' => $row->role,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage());
    exit(1);
}
