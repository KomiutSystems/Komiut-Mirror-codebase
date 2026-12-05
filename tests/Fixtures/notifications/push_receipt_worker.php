<?php

declare(strict_types=1);

use App\Services\Notifications\PushDeliveryReceipts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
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
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    file_put_contents($input['directory'].'/'.$input['name'].'.started', (string) $pid);
    if ($input['hold']) {
        DB::beginTransaction();
    }
    $receipts = app(PushDeliveryReceipts::class);
    $claim = $receipts->claim($input['key'], CarbonImmutable::parse($input['created_at']));
    if ($input['hold']) {
        file_put_contents($input['directory'].'/first.claimed', 'claimed inside transaction');
        $deadline = microtime(true) + 20;
        while (! is_file($input['directory'].'/first.release')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Receipt claim barrier timed out.');
            }
            usleep(10000);
            clearstatcache();
        }
        DB::commit();
    }
    if ($claim !== null) {
        $receipts->complete($input['key'], $claim, 'accepted');
    }
    echo json_encode(['pid' => $pid, 'claimed' => $claim !== null, 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage());
    exit(1);
}
