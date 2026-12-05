<?php

declare(strict_types=1);

use App\Services\Boda\OfferWithdrawalOutbox;
use App\Services\Boda\OfferWithdrawalPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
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
    Carbon::setTestNow(Carbon::parse($input['now']));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($input['now']));
    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '25s'");
    $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
    $entryLevel = DB::transactionLevel();
    file_put_contents($input['directory'].'/'.$input['name'].'.started', (string) $pid);
    $hold = static function (string $point) use ($input, $pid): void {
        file_put_contents($input['directory'].'/'.$input['name'].'.'.$point, (string) $pid);
        $deadline = microtime(true) + 20;
        do {
            clearstatcache();
            if (is_file($input['directory'].'/'.$input['name'].'.release')) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Withdrawal process barrier timed out.');
    };
    $publisher = new class($input, $pid, $hold) extends OfferWithdrawalPublisher
    {
        public array $calls = [];

        public function __construct(private readonly array $input, private readonly int $pid, private readonly Closure $hold) {}

        public function broadcast(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason, CarbonImmutable $occurredAt): void
        {
            $this->publish('broadcast', func_get_args());
        }

        public function push(int $recipientUserId, string $brand, int $rideId, int $riderId, int $offerId, string $reason, CarbonImmutable $occurredAt): void
        {
            $this->publish('push', func_get_args());
        }

        private function publish(string $channel, array $arguments): void
        {
            $arguments[6] = $arguments[6]->utc()->toIso8601String();
            $call = [
                'worker' => $this->input['name'], 'pid' => $this->pid, 'channel' => $channel,
                'arguments' => $arguments, 'transaction_level' => DB::transactionLevel(),
            ];
            $this->calls[] = $call;
            file_put_contents($this->input['directory'].'/channels.jsonl', json_encode($call, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
            if (($this->input['hold_at'] ?? null) === $channel) {
                ($this->hold)($channel);
            }
            if ($channel === 'broadcast' && ($this->input['crash_broadcast'] ?? false)) {
                // Simulate process death: no exception handler/finally can release the lease.
                exit(73);
            }
        }
    };
    $app->instance(OfferWithdrawalPublisher::class, $publisher);
    $outbox = app(OfferWithdrawalOutbox::class);
    $claimed = null;
    $queued = null;
    if ($input['action'] === 'claim_hold') {
        DB::beginTransaction();
        $claim = $outbox->claim($input['id']);
        $claimed = $claim?->lease_token;
        $hold('claimed');
        DB::commit();
    } elseif ($input['action'] === 'claim') {
        $claimed = $outbox->claim($input['id'])?->lease_token;
    } elseif ($input['action'] === 'recover') {
        if (($input['hold_at'] ?? null) === 'selected') {
            $held = false;
            DB::listen(static function (QueryExecuted $query) use ($hold, &$held): void {
                if (! $held && str_starts_with($query->sql, 'select "id" from "boda_offer_withdrawals"')) {
                    $held = true;
                    $hold('selected');
                }
            });
        }
        $queued = $outbox->recover(100);
    } else {
        $outbox->process($input['id']);
    }
    echo json_encode([
        'pid' => $pid, 'transaction_level_at_entry' => $entryLevel,
        'transaction_level_at_exit' => DB::transactionLevel(),
        'claim' => $claimed, 'queued' => $queued, 'calls' => $publisher->calls,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage());
    exit(1);
}
