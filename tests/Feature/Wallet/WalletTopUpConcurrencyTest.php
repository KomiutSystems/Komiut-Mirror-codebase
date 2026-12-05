<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Models\Wallet;
use App\Services\Wallet\WalletAccountNumber;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real committed fixtures and independent processes; intentionally no RefreshDatabase. */
final class WalletTopUpConcurrencyTest extends TestCase
{
    private Connection $database;

    private Connection $observer;

    private array $workerConfig;

    private string $directory;

    private array $workers = [];

    private ?int $genderId = null;

    private ?int $userId = null;

    private ?int $walletId = null;

    private int $attemptId;

    private string $nonce;

    private string $checkout;

    private string $receipt;

    private string $accountNo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('pgsql', config('database.default'));
        $this->assertTrue(Schema::hasTable('wallet_top_ups'));
        $this->database = DB::connection();
        $this->assertSame(0, $this->database->transactionLevel(), 'Fixtures must be committed, never wrapped by RefreshDatabase.');
        Http::preventStrayRequests();
        Bus::fake();

        $config = config('database.connections.pgsql');
        $config['url'] = null;
        config(['database.connections.wallet_race_observer' => $config]);
        $this->observer = DB::connection('wallet_race_observer');
        $this->assertSame(0, $this->observer->transactionLevel());
        $this->assertNotSame(
            $this->database->selectOne('select pg_backend_pid() as pid')->pid,
            $this->observer->selectOne('select pg_backend_pid() as pid')->pid,
        );
        $identity = strtoupper(bin2hex(random_bytes(8)));
        $this->directory = sys_get_temp_dir().'/wallet-race-'.$identity;
        mkdir($this->directory, 0700, true);
        $this->checkout = 'ws_CO_P3A_'.$identity;
        $this->receipt = 'P3A'.$identity;
        $this->nonce = bin2hex(random_bytes(32));
        $this->workerConfig = [
            'app.env' => 'testing', 'app.key' => config('app.key'), 'app.timezone' => 'UTC',
            'database.default' => 'pgsql', 'database.connections.pgsql' => $config,
            'cache.default' => 'array', 'queue.default' => 'sync', 'brands' => config('brands'),
            'services.mpesa.live' => false,
            'wallet.float.short_code' => '400200',
            'wallet.float.consumer_key' => 'offline-race-key',
            'wallet.float.consumer_secret' => 'offline-race-secret',
            'wallet.float.pass_key' => 'offline-race-pass',
            'wallet.top_up_sources' => [['id' => 'mpesa', 'available' => true], ['id' => 'ncba', 'available' => false]],
        ];

        $this->genderId = (int) $this->database->table('genders')->insertGetId([
            'name' => 'Wallet race '.$identity, 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->userId = (int) $this->database->table('users')->insertGetId([
            'firstname' => 'Wallet', 'lastname' => 'Race', 'email' => $identity.'@example.test',
            'phone' => '2547'.random_int(10000000, 99999999), 'password' => 'unused-offline-password',
            'dob' => '1990-01-01', 'gender_id' => $this->genderId, 'status' => true, 'type' => 'passenger',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->walletId = (int) $this->database->table('wallets')->insertGetId([
            'user_id' => $this->userId,
            'balance_cents' => 0, 'status' => 'active', 'tap_limit_cents' => 50000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->accountNo = $this->database->transaction(fn (): string => WalletAccountNumber::forWallet(
            Wallet::whereKey($this->walletId)->lockForUpdate()->firstOrFail(),
        ));
        $this->assertSame($this->accountNo, WalletAccountNumber::normalise($this->accountNo));
        $this->attemptId = (int) $this->database->table('wallet_top_ups')->insertGetId([
            'wallet_id' => $this->walletId, 'amount_cents' => 50000, 'rail' => 'mpesa', 'status' => 'pending',
            'phone' => '254712345678', 'idempotency_key' => 'p3a-race:'.$identity,
            'rail_reference' => $this->checkout, 'callback_nonce' => $this->nonce,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0);
            }
        }
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            if ($this->walletId !== null) {
                $this->database->table('wallet_top_ups')->where('wallet_id', $this->walletId)->delete();
                $this->database->table('wallet_transactions')->where('wallet_id', $this->walletId)->delete();
                $this->database->table('wallets')->where('id', $this->walletId)->delete();
            }
            if (isset($this->receipt)) {
                $this->database->table('mpesas')->whereIn('TransID', [$this->receipt, $this->receipt.'B', 'stk-'.$this->checkout])->delete();
            }
            if ($this->userId !== null) {
                $this->database->table('users')->where('id', $this->userId)->delete();
            }
            if ($this->genderId !== null) {
                $this->database->table('genders')->where('id', $this->genderId)->delete();
            }
            DB::purge('wallet_race_observer');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $this->app['files']->deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    #[Test]
    public function recovery_without_a_receipt_racing_a_real_receipt_callback_credits_the_attempt_once(): void
    {
        $recovery = $this->worker('recovery', 'recovery', holdAt: 'attempt_lock');
        $held = $this->awaitFile('recovery.held', $recovery);
        $callback = $this->worker('callback', 'callback');
        $started = $this->awaitFile('callback.started', $callback);
        $overlap = $this->awaitBlockedOrFinished($callback, 'callback', (int) $started['pid']);
        $this->assertTrue($recovery->isRunning(), 'The callback must overlap the paused recovery settlement.');
        touch($this->directory.'/recovery.release');
        $one = $this->workerResult($recovery);
        $two = $this->workerResult($callback);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(1, $one['query_calls']);
        $this->assertSame(0, $one['failures']);
        $this->assertSame('completed', $two['status']);
        $this->assertCreditOnce('Callback/recovery overlap='.$overlap.'; recovery settlement transaction level='.$held['transaction_level']);
        $this->assertGreaterThan(0, $held['transaction_level'], 'The attempt lock must survive through the economic credit and settlement.');
    }

    #[Test]
    #[DataProvider('callbackReceipts')]
    public function overlapping_success_callbacks_credit_one_attempt_once_even_with_different_claimed_receipts(bool $sameReceipt): void
    {
        $first = $this->worker('first', 'callback', holdAt: 'attempt_lock');
        $held = $this->awaitFile('first.held', $first);
        $second = $this->worker('second', 'callback', receipt: $sameReceipt ? $this->receipt : $this->receipt.'B');
        $started = $this->awaitFile('second.started', $second);
        $overlap = $this->awaitBlockedOrFinished($second, 'second', (int) $started['pid']);
        $this->assertTrue($first->isRunning());
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame('completed', $one['status']);
        $this->assertSame('completed', $two['status']);
        $this->assertSame(1, $one['query_calls']);
        $this->assertCreditOnce('Duplicate callback overlap='.$overlap.'; first settlement transaction level='.$held['transaction_level']);
    }

    public static function callbackReceipts(): array
    {
        return ['same receipt' => [true], 'different claimed receipt for the same verified checkout' => [false]];
    }

    #[Test]
    public function process_death_before_marking_settled_rolls_back_money_and_a_later_callback_credits_once(): void
    {
        $crashed = $this->worker('crashed', 'recovery', crashBeforeSettlement: true);
        $this->assertSame(73, $crashed->wait(), $crashed->getErrorOutput().$crashed->getOutput());
        $boundary = $this->awaitFile('crashed.before_settlement', $crashed);
        $this->assertSame(0, (int) $this->database->table('wallets')->where('id', $this->walletId)->value('balance_cents'), 'Process death must not leave committed money without its settled attempt.');
        $this->assertSame(0, $this->database->table('wallet_transactions')->where('wallet_id', $this->walletId)->count());
        $this->assertNull($this->database->table('wallet_top_ups')->where('id', $this->attemptId)->value('wallet_transaction_id'));
        $this->assertGreaterThan(0, $boundary['transaction_level']);
        $this->assertSame([0], array_values(array_unique($boundary['http_transaction_levels'])));
        $this->assertSame(1, $boundary['query_calls']);

        $retry = $this->workerResult($this->worker('retry', 'callback'));
        $this->assertNotSame($boundary['pid'], $retry['pid']);
        $this->assertSame('completed', $retry['status']);
        $this->assertSame(1, $retry['query_calls']);
        $this->assertCreditOnce();
    }

    #[Test]
    public function a_stale_recovery_denial_cannot_overwrite_a_callback_that_completed_while_http_was_pending(): void
    {
        $recovery = $this->worker('denial', 'recovery_denied', holdAt: 'provider');
        $held = $this->awaitFile('denial.held', $recovery);
        $this->assertSame(0, $held['transaction_level'], 'No lock may be held while awaiting provider verification.');
        $success = $this->workerResult($this->worker('success', 'callback'));
        $this->assertTrue($recovery->isRunning(), 'The callback must finish during the pending recovery query.');
        $this->assertCreditOnce();
        touch($this->directory.'/denial.release');
        $denial = $this->workerResult($recovery);

        $this->assertNotSame($success['pid'], $denial['pid']);
        $this->assertSame(0, $denial['failures']);
        $this->assertSame(1, $denial['query_calls']);
        $this->assertCreditOnce('A stale query refusal must not change a durably completed attempt.');
    }

    #[Test]
    public function a_stale_failure_callback_cannot_overwrite_a_later_successful_settlement(): void
    {
        $failure = $this->worker('failure', 'callback_denied', holdAt: 'attempt_snapshot');
        $held = $this->awaitFile('failure.held', $failure);
        $this->assertSame(0, $held['transaction_level']);
        $success = $this->workerResult($this->worker('success', 'callback'));
        $this->assertTrue($failure->isRunning(), 'The successful settlement must overlap the stale callback snapshot.');
        $this->assertCreditOnce();
        touch($this->directory.'/failure.release');
        $refused = $this->workerResult($failure);

        $this->assertNotSame($success['pid'], $refused['pid']);
        $this->assertSame(0, $refused['query_calls']);
        $this->assertCreditOnce('A stale callback refusal must not change a durably completed attempt.');
    }

    #[Test]
    #[DataProvider('manualPayments')]
    public function concurrent_manual_confirmations_preserve_each_real_payment_and_replay_the_same_payment_once(bool $samePayment): void
    {
        $this->database->table('wallet_top_ups')->where('id', $this->attemptId)->update([
            'rail_reference' => null, 'callback_nonce' => null,
        ]);
        $firstPayment = $this->manualPayment($this->receipt);
        $secondPayment = $samePayment ? $firstPayment : $this->manualPayment($this->receipt.'B');
        $first = $this->worker('first', 'manual', holdAt: 'manual_match', paymentId: $firstPayment);
        $held = $this->awaitFile('first.held', $first);
        $second = $this->worker('second', 'manual', paymentId: $secondPayment);
        $started = $this->awaitFile('second.started', $second);
        $overlap = $this->awaitBlockedOrFinished($second, 'second', (int) $started['pid']);
        $this->assertTrue($first->isRunning(), 'The confirmations must overlap the first matching-attempt read.');
        touch($this->directory.'/first.release');
        $one = $this->workerResult($first);
        $two = $this->workerResult($second);

        $this->assertNotSame($one['pid'], $two['pid']);
        $this->assertSame(0, $one['query_calls']);
        $this->assertSame(0, $two['query_calls']);
        $this->assertSame([], $one['http_transaction_levels']);
        $this->assertSame([], $two['http_transaction_levels']);
        $this->assertNotNull($one['entry_id']);
        $this->assertNotNull($two['entry_id']);
        $expectedCount = $samePayment ? 1 : 2;
        $entries = $this->database->table('wallet_transactions')->where('wallet_id', $this->walletId)->orderBy('id')->get();
        $histories = $this->database->table('wallet_top_ups')->where('wallet_id', $this->walletId)->orderBy('id')->get();
        $this->assertSame(50000 * $expectedCount, (int) $this->database->table('wallets')->where('id', $this->walletId)->value('balance_cents'));
        $this->assertCount($expectedCount, $entries);
        $this->assertCount($expectedCount, $histories, 'Every real payment needs its own settled history; overlap='.$overlap);
        $entryIds = $entries->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $this->assertSame($entryIds, $histories->pluck('wallet_transaction_id')->map(fn ($id): int => (int) $id)->sort()->values()->all());
        $paymentIds = array_values(array_unique([$firstPayment, $secondPayment]));
        sort($paymentIds, SORT_NUMERIC);
        $this->assertSame($paymentIds, $entries->pluck('mpesa_id')->map(fn ($id): int => (int) $id)->sort()->values()->all());
        foreach ($histories as $history) {
            $entry = $entries->firstWhere('id', $history->wallet_transaction_id);
            $this->assertSame('completed', $history->status);
            $this->assertSame(50000, (int) $history->amount_cents);
            $this->assertNull($history->failure_reason);
            $this->assertNotNull($history->completed_at);
            $this->assertNotNull($entry);
            $this->assertSame((int) $entry->mpesa_id, (int) $history->mpesa_id);
            $this->assertSame('top_up', $entry->kind);
            $this->assertSame(50000, (int) $entry->amount_cents);
        }
        if ($samePayment) {
            $this->assertSame($one['entry_id'], $two['entry_id']);
        } else {
            $this->assertNotSame($one['entry_id'], $two['entry_id']);
        }
        $this->assertGreaterThan(0, $held['transaction_level'], 'Manual matching must share the credit and settlement transaction.');
    }

    public static function manualPayments(): array
    {
        return ['different payments retain both credits and histories' => [false], 'same payment replay retains one credit and history' => [true]];
    }

    private function manualPayment(string $receipt): int
    {
        return (int) $this->database->table('mpesas')->insertGetId([
            'TransID' => $receipt, 'TransAmount' => '500', 'MSISDN' => '254712345678',
            'TransTime' => now(), 'FirstName' => 'Offline', 'BillRefNumber' => $this->accountNo,
            'BusinessShortCode' => '400200', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertCreditOnce(string $message = ''): void
    {
        $entries = $this->database->table('wallet_transactions')->where('wallet_id', $this->walletId)->get();
        $this->assertSame(50000, (int) $this->database->table('wallets')->where('id', $this->walletId)->value('balance_cents'), $message);
        $this->assertCount(1, $entries, $message);
        $entry = $entries->sole();
        $this->assertSame('top_up', $entry->kind);
        $this->assertSame(50000, (int) $entry->amount_cents);
        $this->assertSame(50000, (int) $entry->balance_after_cents);
        $attempt = $this->database->table('wallet_top_ups')->where('id', $this->attemptId)->sole();
        $this->assertSame('completed', $attempt->status);
        $this->assertSame((int) $entry->id, (int) $attempt->wallet_transaction_id);
        $this->assertSame((int) $entry->mpesa_id, (int) $attempt->mpesa_id);
        $this->assertNull($attempt->failure_reason);
        $this->assertNotNull($attempt->completed_at);
    }

    private function worker(string $name, string $action, string $holdAt = '', ?string $receipt = null, bool $crashBeforeSettlement = false, ?int $paymentId = null): Process
    {
        $database = $this->workerConfig['database.connections.pgsql'];
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/wallet/top_up_worker.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $database['host'], 'DB_PORT' => (string) $database['port'],
            'DB_DATABASE' => (string) $database['database'], 'DB_USERNAME' => (string) $database['username'],
            'DB_PASSWORD' => (string) $database['password'],
        ], json_encode([
            'config' => $this->workerConfig, 'directory' => $this->directory,
            'name' => $name, 'action' => $action, 'hold_at' => $holdAt,
            'attempt_id' => $this->attemptId, 'nonce' => $this->nonce,
            'checkout' => $this->checkout, 'receipt' => $receipt ?? $this->receipt,
            'crash_before_settlement' => $crashBeforeSettlement,
            'wallet_id' => $this->walletId, 'account_no' => $this->accountNo, 'payment_id' => $paymentId,
        ], JSON_THROW_ON_ERROR), 35);
        $this->workers[] = $worker;
        $worker->start();

        return $worker;
    }

    private function awaitFile(string $name, Process $worker): array
    {
        $deadline = microtime(true) + 12;
        do {
            clearstatcache();
            if (is_file($this->directory.'/'.$name)) {
                return json_decode(file_get_contents($this->directory.'/'.$name), true, 512, JSON_THROW_ON_ERROR);
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('Worker never reached '.$name.'.');
    }

    private function awaitBlockedOrFinished(Process $worker, string $name, int $pid): string
    {
        $deadline = microtime(true) + 10;
        do {
            clearstatcache();
            if (is_file($this->directory.'/'.$name.'.done')) {
                return 'finished while the first worker remained paused';
            }
            $state = $this->observer->selectOne('select wait_event_type, query from pg_stat_activity where pid = ?', [$pid]);
            if ($state?->wait_event_type === 'Lock' && (str_contains($state->query, 'wallet_top_ups') || str_contains($state->query, 'wallets'))) {
                return 'independent PostgreSQL lock wait';
            }
            $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->fail('The second worker neither completed nor waited on a settlement row lock.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
        $result = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(0, $result['transaction_level_at_entry']);
        $this->assertSame(0, $result['transaction_level_at_exit']);
        $this->assertSame(array_fill(0, count($result['http_transaction_levels']), 0), $result['http_transaction_levels'], 'All provider verification must precede settlement locks.');
        $this->assertLessThanOrEqual(1, $result['query_calls']);

        return $result;
    }
}
