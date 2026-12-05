<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\WalletEntryKind;
use App\Enums\WalletTopUpRail;
use App\Enums\WalletTopUpStatus;
use App\Models\Mpesa;
use App\Models\Wallet;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletAccountNumber;
use App\Services\Wallet\WalletService;
use App\Services\Wallet\WalletTopUpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Queues\QueueTestCase;

final class WalletSettlementAtomicityTest extends QueueTestCase
{
    private array $providerAnswer = ['ResultCode' => '0'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.mpesa.live' => false,
            'wallet.float.short_code' => '400200',
            'wallet.float.consumer_key' => 'offline-key',
            'wallet.float.consumer_secret' => 'offline-secret',
            'wallet.float.pass_key' => 'offline-pass',
            'wallet.top_up_sources' => [['id' => 'mpesa', 'available' => true]],
        ]);
        $fixtureLevel = DB::transactionLevel();
        Http::fake([
            '*oauth/v1/generate*' => function () use ($fixtureLevel) {
                $this->assertSame($fixtureLevel, DB::transactionLevel());

                return Http::response(['access_token' => 'offline-token', 'expires_in' => 3600]);
            },
            '*stkpushquery/v1/query*' => function () use ($fixtureLevel) {
                $this->assertSame($fixtureLevel, DB::transactionLevel(), 'Settlement must not hold another transaction during provider verification.');

                return Http::response($this->providerAnswer);
            },
        ]);
    }

    private function attempt(bool $stk = true): WalletTopUp
    {
        $user = $this->makeUser();
        $wallet = DB::transaction(function () use ($user): Wallet {
            $wallet = app(WalletService::class)->lock((int) $user->id);
            WalletAccountNumber::forWallet($wallet);

            return $wallet->refresh();
        });

        return WalletTopUp::create([
            'wallet_id' => $wallet->id, 'amount_cents' => 50000,
            'rail' => WalletTopUpRail::Mpesa, 'status' => WalletTopUpStatus::Pending,
            'phone' => '254712345678', 'idempotency_key' => 'atomic:'.bin2hex(random_bytes(8)),
            'rail_reference' => $stk ? 'ws_ATOMIC_'.bin2hex(random_bytes(8)) : null,
            'callback_nonce' => $stk ? bin2hex(random_bytes(32)) : null,
        ]);
    }

    private function payment(WalletTopUp $attempt, string $receipt, int $cents = 50000): Mpesa
    {
        return Mpesa::withoutGlobalScopes()->create([
            'TransID' => $receipt, 'TransAmount' => (string) ($cents / 100),
            'MSISDN' => $attempt->phone, 'TransTime' => now(), 'FirstName' => 'Offline',
            'BillRefNumber' => $attempt->wallet->account_no,
        ]);
    }

    private function callbackPayload(string $receipt): array
    {
        return ['ResultCode' => 0, 'CallbackMetadata' => ['Item' => [
            ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
            ['Name' => 'Amount', 'Value' => 500],
        ]]];
    }

    private function confirm(WalletTopUp $attempt, Mpesa $payment): ?WalletTransaction
    {
        return app(WalletTopUpService::class)->settleFromConfirmation([
            'BusinessShortCode' => '400200', 'BillRefNumber' => $attempt->wallet->account_no,
        ], $payment);
    }

    private function legacyCredit(WalletTopUp $attempt, string $receipt, array $overrides = []): WalletTransaction
    {
        $payment = $this->payment($attempt, $receipt);

        return app(WalletService::class)->credit(
            (int) $attempt->wallet->user_id, 50000, WalletEntryKind::TopUp, 'topup:mpesa:'.$payment->id,
            array_replace([
                'mpesa_id' => $payment->id,
                'meta' => ['top_up_id' => $attempt->id, 'trans_id' => $receipt, 'via' => 'stk_callback'],
            ], $overrides),
        );
    }

    #[Test]
    public function a_completion_write_failure_rolls_back_the_stk_credit_and_the_recovery_retries_once(): void
    {
        $attempt = $this->attempt();
        $fail = true;
        $injections = 0;
        WalletTopUp::updating(static function (WalletTopUp $row) use (&$fail, &$injections): void {
            if ($fail && $row->wallet_transaction_id !== null) {
                $injections++;
                throw new RuntimeException('Injected completion write failure');
            }
        });

        $this->postJson('/api/wallet/top-ups/'.$attempt->callback_nonce.'/callback', [
            'Body' => ['stkCallback' => $this->callbackPayload('ATOMICROLLBACK')],
        ])->assertOk()->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

        $this->assertSame(1, $injections, 'The failure must happen after credit and at the completion write.');
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(0, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertNull($attempt->fresh()->wallet_transaction_id);
        $this->assertSame('ATOMICROLLBACK', $attempt->fresh()->rail_receipt);
        $this->assertFalse(Mpesa::withoutGlobalScopes()->where('TransID', 'ATOMICROLLBACK')->exists());
        $fail = false;
        $service = app(WalletTopUpService::class);
        $this->assertSame(['recovered' => 1, 'failures' => 0], $service->recoverPendingStkAttempts());
        $this->assertSame(['recovered' => 0, 'failures' => 0], $service->recoverPendingStkAttempts());
        $this->assertSame(50000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertSame(1, WalletTransaction::count());
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
    }

    #[Test]
    public function a_manual_completion_failure_rolls_back_money_but_keeps_the_independent_payment(): void
    {
        $attempt = $this->attempt(false);
        $payment = $this->payment($attempt, 'MANUALROLLBACK', 40000);
        $fail = true;
        WalletTopUp::updating(static function (WalletTopUp $row) use (&$fail): void {
            if ($fail && $row->wallet_transaction_id !== null) {
                throw new RuntimeException('Injected manual completion failure');
            }
        });
        try {
            $this->confirm($attempt, $payment);
            $this->fail('The injected completion failure must reach the caller.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected manual completion failure', $error->getMessage());
        }
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(0, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertNotNull($payment->fresh());
        $fail = false;
        $first = $this->confirm($attempt, $payment);
        $second = $this->confirm($attempt, $payment);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, WalletTopUp::count(), 'Replay must not invent another history row.');
        $this->assertSame(40000, (int) $attempt->fresh()->amount_cents, 'Manual money uses the received amount.');
        $this->assertSame(40000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_unique_ledger_reference_is_bound_to_the_attempt_independently_of_receipt_spelling(): void
    {
        $attempt = $this->attempt();
        $service = app(WalletTopUpService::class);
        $service->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('FIRSTRECEIPT'));
        $entry = WalletTransaction::sole();
        $this->assertSame('topup:attempt:'.$attempt->id, $entry->reference);
        $this->assertTrue(Schema::hasIndex('wallet_transactions', ['reference'], 'unique'));
        $before = $entry->getAttributes();
        // Emulate a missing completion link while keeping the immutable credit.
        $attempt->refresh()->forceFill(['wallet_transaction_id' => null, 'mpesa_id' => null, 'status' => 'pending', 'completed_at' => null])->save();
        $this->assertNull($attempt->fresh()->wallet_transaction_id);
        $this->assertSame(WalletTopUpStatus::Pending, $attempt->fresh()->status);
        $service->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('DIFFERENTRECEIPT'));
        $this->assertSame(1, WalletTransaction::count());
        $this->assertSame(50000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertSame($entry->id, $attempt->fresh()->wallet_transaction_id);
        $this->assertSame($before, $entry->fresh()->getAttributes());
        $this->assertFalse(Mpesa::withoutGlobalScopes()->where('TransID', 'DIFFERENTRECEIPT')->exists());
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
    }

    #[Test]
    public function an_exact_old_credit_is_linked_without_rewriting_the_ledger_or_adding_money(): void
    {
        $attempt = $this->attempt();
        $entry = $this->legacyCredit($attempt, 'LEGACYEXACT');
        $before = $entry->fresh()->getAttributes();
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(1);
        app(WalletTopUpService::class)->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('LATERALIAS'));
        $this->assertSame($before, $entry->fresh()->getAttributes());
        $this->assertSame($entry->id, $attempt->fresh()->wallet_transaction_id);
        $this->assertSame($entry->mpesa_id, $attempt->fresh()->mpesa_id);
        $this->assertSame(50000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertSame(1, WalletTransaction::count());
        $this->assertFalse(Mpesa::withoutGlobalScopes()->where('TransID', 'LATERALIAS')->exists());
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
    }

    #[Test]
    public function two_old_credits_for_one_attempt_are_reported_and_never_guessed_or_reversed(): void
    {
        $attempt = $this->attempt();
        $this->legacyCredit($attempt, 'LEGACYREAL');
        $this->legacyCredit($attempt, 'stk-'.$attempt->rail_reference);
        $before = WalletTransaction::orderBy('id')->get()->map->getAttributes()->all();
        $this->assertSame(['recovered' => 0, 'failures' => 1], app(WalletTopUpService::class)->recoverPendingStkAttempts());
        $this->assertSame($before, WalletTransaction::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(100000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertNull($attempt->fresh()->wallet_transaction_id);
        $this->artisan('wallet:reconcile --quiet-when-clean')
            ->expectsOutputToContain('multiple credits claim top-up attempt')->assertExitCode(1);
    }

    #[Test]
    #[DataProvider('invalidLegacyLinks')]
    public function inconsistent_old_credit_evidence_refuses_new_money(string $change): void
    {
        $attempt = $this->attempt();
        $entry = $this->legacyCredit($attempt, 'LEGACYINVALID');
        if ($change === 'amount') {
            $attempt->update(['amount_cents' => 60000]);
        } elseif ($change === 'payment') {
            Mpesa::withoutGlobalScopes()->whereKey($entry->mpesa_id)->update(['TransAmount' => '100']);
        } elseif ($change === 'owner') {
            $other = $this->attempt();
            DB::table('wallet_transactions')->where('id', $entry->id)->update(['wallet_id' => $other->wallet_id]);
        } else {
            $other = $this->attempt();
            $other->forceFill(['status' => 'completed', 'wallet_transaction_id' => $entry->id, 'mpesa_id' => $entry->mpesa_id])->save();
        }
        $before = WalletTransaction::orderBy('id')->get()->map->getAttributes()->all();
        try {
            app(WalletTopUpService::class)->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('NEWCLAIM'));
            $this->fail('Inconsistent historical evidence cannot authorize another credit.');
        } catch (LogicException) {
            $this->assertNull($attempt->fresh()->wallet_transaction_id);
        }
        $this->assertSame($before, WalletTransaction::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertFalse(Mpesa::withoutGlobalScopes()->where('TransID', 'NEWCLAIM')->exists());
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(1);
    }

    public static function invalidLegacyLinks(): array
    {
        return [['amount'], ['payment'], ['owner'], ['other_attempt']];
    }

    #[Test]
    #[DataProvider('failedStates')]
    public function a_late_success_receipt_remains_recoverable_after_failure(string $status): void
    {
        $attempt = $this->attempt();
        $attempt->update(['status' => $status, 'failure_reason' => 'Earlier refusal']);
        $this->providerAnswer = ['errorCode' => 'offline-unavailable'];
        $service = app(WalletTopUpService::class);
        $service->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('LATEPAID'));
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame('LATEPAID', $attempt->fresh()->rail_receipt);
        $this->providerAnswer = ['ResultCode' => '0'];
        $this->assertSame(['recovered' => 1, 'failures' => 0], $service->recoverPendingStkAttempts());
        $this->assertSame(WalletTopUpStatus::Completed, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->failure_reason);
        $this->assertSame(50000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
    }

    public static function failedStates(): array
    {
        return [['failed'], ['cancelled']];
    }

    #[Test]
    public function a_manual_payment_does_not_consume_a_prompt_waiting_for_its_provider_reference(): void
    {
        $attempt = $this->attempt();
        $reference = $attempt->rail_reference;
        $attempt->update(['rail_reference' => null]);
        $payment = $this->payment($attempt, 'SEPARATEMANUAL');
        $this->confirm($attempt, $payment);
        $this->assertSame(WalletTopUpStatus::Pending, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->wallet_transaction_id);
        $this->assertSame(2, WalletTopUp::count());
        $attempt->update(['rail_reference' => $reference]);
        app(WalletTopUpService::class)->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('PROMPTPAYMENT'));
        $this->assertSame(2, WalletTransaction::count());
        $this->assertSame(100000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
    }

    #[Test]
    public function repairing_an_old_manual_attempt_does_not_absorb_a_different_new_payment(): void
    {
        $attempt = $this->attempt(false);
        $attempt->update(['amount_cents' => 60000]);
        $old = $this->legacyCredit($attempt, 'OLDMANUAL', ['meta' => ['top_up_id' => $attempt->id]]);
        $new = $this->payment($attempt, 'NEWMANUAL', 30000);
        $entry = $this->confirm($attempt, $new);
        $this->assertSame($old->id, $attempt->fresh()->wallet_transaction_id);
        $this->assertSame(50000, (int) $attempt->fresh()->amount_cents);
        $this->assertNotSame($old->id, $entry->id);
        $this->assertSame(2, WalletTopUp::count());
        $this->assertSame(2, WalletTransaction::count());
        $this->assertSame(80000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
    }

    #[Test]
    public function contradictory_canonical_and_metadata_attempt_identities_are_not_repaired(): void
    {
        $attempt = $this->attempt();
        $other = $this->attempt();
        $other->update(['wallet_id' => $attempt->wallet_id]);
        $entry = $this->legacyCredit($attempt, 'CONFLICTINGIDENTITY');
        DB::table('wallet_transactions')->where('id', $entry->id)->update([
            'reference' => 'topup:attempt:'.$attempt->id,
            'meta' => json_encode(['top_up_id' => $other->id, 'via' => 'stk_callback'], JSON_THROW_ON_ERROR),
        ]);
        $before = $entry->fresh()->getAttributes();
        try {
            app(WalletTopUpService::class)->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('NEWCONFLICTCLAIM'));
            $this->fail('Conflicting attempt identities must require reconciliation.');
        } catch (LogicException) {
            $this->assertNull($attempt->fresh()->wallet_transaction_id);
            $this->assertNull($other->fresh()->wallet_transaction_id);
        }
        $this->assertSame($before, $entry->fresh()->getAttributes());
        $this->assertSame(1, WalletTransaction::count());
        $this->assertSame(50000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(1);
    }

    #[Test]
    public function reconciliation_detects_broken_completed_links_without_modifying_money(): void
    {
        $attempt = $this->attempt();
        $attempt->forceFill(['status' => 'completed', 'wallet_transaction_id' => 999999999, 'mpesa_id' => 999999999])->save();
        $this->artisan('wallet:reconcile --quiet-when-clean')
            ->expectsOutputToContain('settled top-up links disagree with their ledger credit')->assertExitCode(1);
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(0, (int) $attempt->wallet->fresh()->balance_cents);
    }

    #[Test]
    public function reconciliation_detects_a_missing_payment_even_when_attempt_and_ledger_ids_agree(): void
    {
        $attempt = $this->attempt();
        app(WalletTopUpService::class)->applyRailVerdict($attempt->callback_nonce, $this->callbackPayload('MISSINGPAYMENT'));
        $entry = WalletTransaction::sole();
        DB::table('mpesas')->where('id', $entry->mpesa_id)->delete();
        $this->assertSame($entry->mpesa_id, $attempt->fresh()->mpesa_id);
        $this->artisan('wallet:reconcile --quiet-when-clean')
            ->expectsOutputToContain('no M-Pesa payment behind it')->assertExitCode(1);
        $this->assertSame(50000, (int) $attempt->wallet->fresh()->balance_cents);
        $this->assertSame(1, WalletTransaction::count());
    }

    #[Test]
    public function reconcile_flags_a_paid_prompt_whose_reference_was_lost(): void
    {
        $attempt = $this->attempt();
        $this->artisan('wallet:reconcile --quiet-when-clean')->assertExitCode(0);
        // Daraja accepted the push but our HTTP call timed out: no reference, yet the callback paid.
        $attempt->forceFill(['rail_reference' => null, 'rail_receipt' => 'LOSTREPLY', 'status' => 'failed'])->save();

        $this->artisan('wallet:reconcile')
            ->expectsOutputToContain('paid but cannot be verified')->assertExitCode(1);
        $this->assertSame(0, WalletTransaction::count());
    }
}
