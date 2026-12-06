<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\WalletEntryKind;
use App\Enums\WalletTopUpRail;
use App\Enums\WalletTopUpStatus;
use App\Models\Mpesa;
use App\Models\Wallet;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Services\Mpesa\DarajaClient;
use App\Services\Ncba\NcbaStkClient;
use App\Support\Phone;
use App\Support\Shillings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Getting money INTO a wallet.
 *
 * Two rails, and they do not resemble each other:
 *
 *   mpesa  Safaricom Daraja STK on a Komiut paybill. Has a callback.
 *   ncba   NCBA Till STK on 880100. HAS NO CALLBACK -- NCBA's spec learns the
 *          outcome by querying, which is why PollNcbaStkPush exists for fares.
 *
 * Manual payments arrive through trusted C2B confirmations. Daraja STK
 * callbacks and recovery queries verify their own initiation before crediting.
 * Settlement locks the wallet, then the attempt, and commits the ledger and
 * completion together. No provider HTTP runs under those locks.
 *
 * WHAT SETTLEMENT TRUSTS, in order:
 *   1. the shortcode the money landed on (WalletFloat -- the security gate)
 *   2. the account number on the payment (which wallet)
 *   3. the amount ACTUALLY RECEIVED, never the amount requested
 *
 * Manual confirmations use the received amount. Verified STK uses the amount
 * of the stored initiation, never the unauthenticated callback's amount.
 */
final class WalletTopUpService
{
    public function __construct(
        private WalletService $wallet,
        private WalletFloat $float,
        private NcbaStkClient $ncba,
    ) {}

    /**
     * Start a top-up: create the attempt, then ask the rail to prompt.
     *
     * Returns the attempt whatever happens -- a refused prompt is a `failed`
     * row the passenger can see and retry, not an exception that leaves them
     * guessing. Only the checks that happen BEFORE anything is recorded throw.
     */
    public function start(
        int $userId,
        int $shillings,
        WalletTopUpRail $rail,
        ?string $phone,
        string $idempotencyKey,
    ): WalletTopUp {
        // THE IDEMPOTENCY CHECK COMES FIRST, before validation: a retried
        // request must return the original attempt even if the limits have
        // since changed under it, or a passenger whose first tap succeeded
        // would be told their second tap was invalid.
        $existing = WalletTopUp::where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            if ((int) $existing->wallet->user_id !== $userId) {
                throw WalletRefusal::foreignIdempotencyKey();
            }

            return $existing;
        }

        if (! $this->float->railIsLive($rail)) {
            throw WalletRefusal::railUnavailable($rail);
        }

        $this->assertAmountIsAllowed($shillings);

        $msisdn = Phone::msisdn($phone) ?? Phone::msisdn($this->phoneOnFile($userId));

        if ($msisdn === null) {
            throw WalletRefusal::noPhoneToPrompt();
        }

        // MINTED INSIDE THE LOCK. Outside it, two first-ever top-ups with
        // different idempotency keys each mint a code and the second overwrites
        // the first -- the first prompt's payment then arrives under a code no
        // wallet has any more and lands in "matches no wallet", which is real
        // money needing a human to reconcile it.
        [$wallet, $accountNo] = DB::transaction(function () use ($userId) {
            $locked = $this->wallet->lock($userId);

            // The rail needs this NOW, as the AccountReference it echoes back
            // on the confirmation.
            return [$locked, WalletAccountNumber::forWallet($locked)];
        });

        $this->assertRoomOnBalance($wallet, $shillings);

        $attempt = WalletTopUp::create([
            'wallet_id' => $wallet->id,
            'amount_cents' => Shillings::toCents($shillings),
            'rail' => $rail,
            'status' => WalletTopUpStatus::Pending,
            'phone' => $msisdn,
            'idempotency_key' => $idempotencyKey,
            // Minted even for NCBA, which calls nobody back, so every row looks
            // the same and the unique column stays populated -- the same choice
            // MpesaPaymentsController makes for its NCBA pushes.
            'callback_nonce' => bin2hex(random_bytes(32)),
        ]);

        return $this->prompt($attempt, $accountNo, $msisdn, $shillings, $rail);
    }

    /**
     * Ask the rail to put the prompt on the handset.
     *
     * A rail that gives no usable answer leaves the attempt FAILED rather than
     * pending. Pending means "the passenger has a prompt in front of them", and
     * claiming that when no prompt was sent leaves them staring at a spinner
     * until it times out.
     */
    private function prompt(
        WalletTopUp $attempt,
        string $accountNo,
        string $msisdn,
        int $shillings,
        WalletTopUpRail $rail,
    ): WalletTopUp {
        $response = match ($rail) {
            WalletTopUpRail::Mpesa => $this->darajaClient()?->stkPush(
                $msisdn,
                $shillings,
                $accountNo,
                $this->callbackUrl($attempt),
            ),
            WalletTopUpRail::Ncba => $this->ncba->initiate($msisdn, $shillings, $accountNo),
        };

        $reference = $this->referenceFrom($response, $rail);

        if ($reference === null) {
            WalletTopUp::whereKey($attempt->id)->whereNull('wallet_transaction_id')
                ->whereNull('rail_receipt')->where('status', '!=', WalletTopUpStatus::Completed->value)
                ->update(['status' => WalletTopUpStatus::Failed->value, 'failure_reason' => $this->refusalFrom($response)]);

            return $attempt->refresh();
        }

        WalletTopUp::whereKey($attempt->id)->whereNull('rail_reference')->whereNull('wallet_transaction_id')
            ->where('status', '!=', WalletTopUpStatus::Completed->value)
            ->update(['rail_reference' => $reference]);

        return $attempt->refresh();
    }

    /** @param array<string, mixed>|null $response */
    private function referenceFrom(?array $response, WalletTopUpRail $rail): ?string
    {
        if ($response === null) {
            return null;
        }

        return match ($rail) {
            // Daraja: ResponseCode "0" and a CheckoutRequestID means accepted.
            WalletTopUpRail::Mpesa => ((string) ($response['ResponseCode'] ?? '')) === '0'
                ? ($response['CheckoutRequestID'] ?? null)
                : null,

            // NCBA: StatusCode "1" with a null TransactionID is a refusal, per
            // the spec note on NcbaStkClient.
            WalletTopUpRail::Ncba => filled($response['TransactionID'] ?? null)
                ? (string) $response['TransactionID']
                : null,
        };
    }

    /** @param array<string, mixed>|null $response */
    private function refusalFrom(?array $response): string
    {
        if ($response === null) {
            return 'M-Pesa did not respond. Try again in a moment.';
        }

        $said = $response['errorMessage']
            ?? $response['ResponseDescription']
            ?? $response['StatusDescription']
            ?? null;

        return is_string($said) && $said !== ''
            ? mb_substr($said, 0, 200)
            : 'The payment prompt was refused.';
    }

    /**
     * A Komiut-float Daraja client, or null when the paybill is not provisioned.
     *
     * Built per call rather than injected because its credentials are the float
     * account's, not a SACCO's, and the whole point of WalletFloat is that
     * those are absent until somebody provisions them.
     */
    private function darajaClient(): ?DarajaClient
    {
        $shortCode = $this->float->shortCode();

        if ($shortCode === null || ! $this->float->railIsLive(WalletTopUpRail::Mpesa)) {
            return null;
        }

        return new DarajaClient(
            (string) config('wallet.float.consumer_key'),
            (string) config('wallet.float.consumer_secret'),
            $shortCode,
            (string) config('wallet.float.pass_key'),
            (bool) config('services.mpesa.live', true),
        );
    }

    /**
     * Where Daraja posts the result.
     *
     * KEYED ON THE NONCE, not the row id, matching the existing
     * `stk/push/response/{nonce}`: the endpoint is unauthenticated because
     * Safaricom posts it, and a sequential path would let anyone mark another
     * passenger's top-up cancelled.
     *
     * A success callback credits only after an authenticated provider query
     * verifies the stored initiation; the nonce alone never authorizes money.
     */
    private function callbackUrl(WalletTopUp $attempt): string
    {
        return url('/api/wallet/top-ups/'.$attempt->callback_nonce.'/callback');
    }

    /**
     * Credit a wallet from a C2B confirmation, if that is what this payment is.
     *
     * CALLED FOR EVERY CONFIRMATION, so the first two checks are what keep fare
     * money out of wallets:
     *
     *   - the money must have landed on the Komiut float shortcode. Without
     *     this a passenger could type their wallet number into any SACCO's
     *     paybill and be credited with that SACCO's collections.
     *   - the account number must parse as a wallet code. Every fare payment
     *     also carries a BillRefNumber, and WalletAccountNumber::normalise
     *     refuses anything that is not shaped like one of ours.
     *
     * Returns null when the payment is not a wallet top-up, which is the
     * overwhelmingly common case and must be cheap and silent.
     *
     * @param  array<string, mixed>  $fields  the raw confirmation
     */
    public function settleFromConfirmation(array $fields, Mpesa $mpesa): ?WalletTransaction
    {
        if (! $this->float->ownsShortCode($fields['BusinessShortCode'] ?? null)) {
            return null;
        }

        $wallet = WalletAccountNumber::resolve($fields['BillRefNumber'] ?? null);

        if ($wallet === null) {
            // Money on OUR shortcode that matches no wallet. Logged loudly
            // because it is real money with nowhere to go -- a mistyped account
            // number -- and somebody has to reconcile it by hand.
            Log::warning('wallet top-up: payment on the float shortcode matches no wallet', [
                'trans_id' => $mpesa->TransID,
                'account' => $fields['BillRefNumber'] ?? null,
            ]);

            return null;
        }

        // THE AMOUNT RECEIVED, not the amount asked for. A passenger prompted
        // for 500 who sends 400 is credited 400, and one who sends 600 gets
        // 600 -- the bank has the money either way, so anything else creates a
        // discrepancy between the float and the ledger.
        $cents = (int) round(((float) $mpesa->TransAmount) * Shillings::PER_SHILLING);

        if ($cents <= 0) {
            Log::warning('wallet top-up: confirmation carried no amount', ['trans_id' => $mpesa->TransID]);

            return null;
        }

        return DB::transaction(function () use ($wallet, $mpesa, $cents): WalletTransaction {
            $locked = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            // Resolve a replay before selecting another waiting attempt.
            $existing = WalletTransaction::where('mpesa_id', $mpesa->id)->first();
            if ($existing !== null) {
                $this->repairPaymentHistory($locked, $mpesa, $existing);

                return $existing;
            }
            $attempt = $this->matchingAttempt($locked, $mpesa);
            if ($attempt !== null && ($recorded = $this->recordedCredit($attempt, $locked, false)) !== null) {
                $this->markSettled($attempt, $recorded['payment'], $recorded['entry']);
                // The newly received manual payment is separate real money.
                $attempt = null;
            }
            $entry = $this->wallet->credit(
                (int) $locked->user_id, $cents, WalletEntryKind::TopUp, 'topup:mpesa:'.$mpesa->id,
                [
                    'title' => 'Top-up · M-Pesa', 'detail' => $this->detailFor($mpesa), 'mpesa_id' => $mpesa->id,
                    'meta' => ['trans_id' => $mpesa->TransID, 'account_no' => $locked->account_no, 'top_up_id' => $attempt?->id],
                ],
            );
            $this->checkedPayment($entry, $locked, $cents);
            if ((int) $entry->mpesa_id !== (int) $mpesa->id) {
                throw new LogicException('Wallet payment reference needs reconciliation.');
            }
            $this->markSettled($attempt, $mpesa, $entry);

            return $entry;
        });
    }

    /**
     * The pending attempt this payment answers, if any.
     *
     * Matched on the wallet and the attempt still being open, NOT on the
     * amount: a passenger who edits the amount in the M-Pesa prompt still means
     * it for the attempt they started. The oldest open attempt wins, since that
     * is the one they have been waiting on.
     *
     * A payment with no attempt is not an error -- it is somebody paying the
     * paybill by hand.
     */
    private function matchingAttempt(Wallet $wallet, Mpesa $mpesa): ?WalletTopUp
    {
        return WalletTopUp::where('wallet_id', $wallet->id)
            ->whereNull('wallet_transaction_id')
            // AN STK ATTEMPT IS NOT UP FOR GRABS. It settles through its own
            // callback (or the recovery sweep), so letting a MANUAL paybill
            // payment consume it loses the STK payment entirely: the callback
            // then arrives, finds the attempt already settled, returns early,
            // and that money never reaches the ledger. A hand-typed payment
            // always gets its own c2b:{mpesa_id} row instead.
            ->whereNull('rail_reference')
            // start() reserves the attempt before provider HTTP returns its reference.
            ->whereNull('callback_nonce')
            ->whereIn('status', [
                WalletTopUpStatus::Pending->value,
                // A payment that lands after the deadline still settles its
                // attempt. Calling it timed_out was a guess; the money is not.
                WalletTopUpStatus::TimedOut->value,
            ])
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Close the attempt against the money, or record the money as its own
     * completed attempt so the passenger's top-up history is not missing it.
     */
    private function markSettled(?WalletTopUp $attempt, Mpesa $mpesa, WalletTransaction $entry): void
    {
        if ($attempt === null) {
            // firstOrCreate, NOT create: a replayed confirmation gets the
            // already-credited ledger row back from credit() and arrives here
            // again, and a second insert collides on the idempotency key --
            // turning a harmless duplicate delivery into an exception inside
            // the payment ingest, which is exactly what must never happen.
            $history = WalletTopUp::firstOrCreate([
                'idempotency_key' => 'c2b:'.$mpesa->id,
            ], [
                'wallet_id' => $entry->wallet_id,
                'amount_cents' => abs((int) $entry->amount_cents),
                // Manual paybill payments arrive through the same rail the
                // prompt would have used.
                'rail' => WalletTopUpRail::Mpesa,
                'status' => WalletTopUpStatus::Completed,
                'phone' => $mpesa->MSISDN,
                'mpesa_id' => $mpesa->id,
                'wallet_transaction_id' => $entry->id,
                'completed_at' => Carbon::now(),
            ]);
            if ((int) $history->wallet_id !== (int) $entry->wallet_id
                || (int) $history->wallet_transaction_id !== (int) $entry->id
                || (int) $history->mpesa_id !== (int) $mpesa->id
                || $history->status !== WalletTopUpStatus::Completed) {
                throw new LogicException('Wallet payment history needs reconciliation.');
            }

            return;
        }

        if ($attempt->isSettled()) {
            if ((int) $attempt->wallet_transaction_id !== (int) $entry->id) {
                throw new LogicException('Wallet attempt already has a different settlement.');
            }

            return;
        }

        $attempt->status = WalletTopUpStatus::Completed;
        $attempt->mpesa_id = $mpesa->id;
        $attempt->wallet_transaction_id = $entry->id;
        $attempt->amount_cents = abs((int) $entry->amount_cents);
        $attempt->failure_reason = null;
        $attempt->completed_at = Carbon::now();
        $attempt->save();
    }

    /** Repair only an exact recorded credit; never infer money from receipt aliases. */
    private function repairPaymentHistory(Wallet $wallet, Mpesa $payment, WalletTransaction $entry): void
    {
        $this->checkedPayment($entry, $wallet);
        $identity = $this->entryAttemptId($entry);
        $linked = WalletTopUp::where('wallet_transaction_id', $entry->id)->lockForUpdate()->first();
        if ($linked !== null) {
            if (($identity !== null && $identity !== (int) $linked->id)
                || (int) $linked->wallet_id !== (int) $wallet->id
                || (int) $linked->mpesa_id !== (int) $payment->id
                || (int) $linked->amount_cents !== (int) $entry->amount_cents
                || $linked->status !== WalletTopUpStatus::Completed) {
                throw new LogicException('Wallet settlement links need reconciliation.');
            }

            return;
        }
        if ($identity === null) {
            $this->markSettled(null, $payment, $entry);

            return;
        }
        $attempt = WalletTopUp::whereKey($identity)->lockForUpdate()->first();
        if ($attempt === null || $attempt->isSettled() || $attempt->status === WalletTopUpStatus::Completed) {
            throw new LogicException('Wallet settlement history needs reconciliation.');
        }
        $recorded = $this->recordedCredit($attempt, $wallet, $attempt->callback_nonce !== null || $attempt->rail_reference !== null);
        if ($recorded === null || (int) $recorded['entry']->id !== (int) $entry->id) {
            throw new LogicException('Wallet settlement evidence is ambiguous.');
        }
        $this->markSettled($attempt, $payment, $entry);
    }

    /** @return array{entry: WalletTransaction, payment: Mpesa}|null */
    private function recordedCredit(WalletTopUp $attempt, Wallet $wallet, bool $stk): ?array
    {
        if ((int) $attempt->wallet_id !== (int) $wallet->id) {
            throw new LogicException('Wallet attempt owner needs reconciliation.');
        }
        $reference = 'topup:attempt:'.$attempt->id;
        // Two single-predicate lookups, no LIMIT: an OR with LIMIT made the planner
        // seq-scan the ledger under the wallet lock (partial index has no stats).
        $entries = WalletTransaction::where('reference', $reference)->get()
            ->concat(WalletTransaction::where('meta->top_up_id', (string) $attempt->id)->get())
            ->unique('id')->values();
        if ($entries->isEmpty()) {
            return null;
        }
        if ($entries->count() !== 1) {
            throw new LogicException('Multiple wallet credits claim one top-up attempt.');
        }
        $entry = $entries->first();
        $payment = $this->checkedPayment($entry, $wallet, $stk ? (int) $attempt->amount_cents : null);
        if ($this->entryAttemptId($entry) !== (int) $attempt->id
            || ($entry->reference !== $reference && $entry->reference !== 'topup:mpesa:'.$payment->id)
            || ($stk && $entry->reference !== $reference
                && ! in_array($entry->meta['via'] ?? null, ['stk_callback', 'stk_recovery'], true))
            || WalletTopUp::where('wallet_transaction_id', $entry->id)->whereKeyNot($attempt->id)->exists()) {
            throw new LogicException('Wallet credit evidence needs reconciliation.');
        }

        return ['entry' => $entry, 'payment' => $payment];
    }

    private function checkedPayment(WalletTransaction $entry, Wallet $wallet, ?int $expectedCents = null): Mpesa
    {
        $payment = $entry->mpesa_id === null ? null : Mpesa::withoutGlobalScopes()->find($entry->mpesa_id);
        if ((int) $entry->wallet_id !== (int) $wallet->id || $entry->kind !== WalletEntryKind::TopUp
            || (int) $entry->amount_cents <= 0 || $payment === null
            || ($expectedCents !== null && (int) $entry->amount_cents !== $expectedCents)
            || (int) round((float) $payment->TransAmount * Shillings::PER_SHILLING) !== (int) $entry->amount_cents) {
            throw new LogicException('Wallet credit and payment need reconciliation.');
        }

        return $payment;
    }

    /** Both internal identity spellings must agree; malformed ledger evidence fails closed. */
    private function entryAttemptId(WalletTransaction $entry): ?int
    {
        $metaId = $entry->meta['top_up_id'] ?? null;
        $referenceId = str_starts_with($entry->reference, 'topup:attempt:') ? substr($entry->reference, 14) : null;
        foreach ([$metaId, $referenceId] as $id) {
            if ($id !== null && ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
                || (string) $id === '0' || strlen((string) $id) > strlen((string) PHP_INT_MAX)
                || (strlen((string) $id) === strlen((string) PHP_INT_MAX) && strcmp((string) $id, (string) PHP_INT_MAX) > 0))) {
                throw new LogicException('Wallet credit attempt identity is invalid.');
            }
        }
        if ($metaId !== null && $referenceId !== null && (string) $metaId !== (string) $referenceId) {
            throw new LogicException('Wallet credit attempt identities disagree.');
        }

        return $metaId !== null || $referenceId !== null ? (int) ($metaId ?? $referenceId) : null;
    }

    /**
     * The M-Pesa receipt, plus the payer when it was not the wallet's owner.
     *
     * Also sent as `reference`, which looks redundant -- but no widget renders
     * `reference` yet (_EntryRow draws title, detail, time), so this is the only
     * place a passenger can read the number their SMS quotes. Swap it for the
     * payer phone the contract suggests once the ledger shows the receipt.
     */
    private function detailFor(Mpesa $mpesa): string
    {
        $name = trim((string) $mpesa->FirstName);

        return $name === '' ? $mpesa->TransID : $mpesa->TransID.' · '.$name;
    }

    /**
     * Call a pending attempt timed out once its window has passed.
     *
     * NOT failed: `mayStillSettle` keeps these matchable, because an STK prompt
     * dies on the handset long before the money necessarily does, and a
     * passenger whose payment lands late must still be credited.
     *
     * @return int how many were aged out
     */
    public function expireStaleAttempts(): int
    {
        $cutoff = Carbon::now()->subMinutes((int) config('wallet.top_up_expiry_minutes'));

        return WalletTopUp::where('status', WalletTopUpStatus::Pending->value)
            ->whereNull('wallet_transaction_id')
            ->where('created_at', '<', $cutoff)
            ->update([
                'status' => WalletTopUpStatus::TimedOut->value,
                // Deliberately does NOT say the passenger did not pay -- a
                // payment may have landed and failed verification, and the
                // recovery sweep is still looking for it.
                'failure_reason' => 'Still waiting for this payment to confirm.',
                'updated_at' => Carbon::now(),
            ]);
    }

    /**
     * Apply Safaricom's STK verdict to an attempt -- including crediting it.
     *
     * THIS IS WHERE AN STK TOP-UP IS ACTUALLY CREDITED, and that is not a
     * convenience. A Lipa-na-M-Pesa-Online payment is delivered to the STK
     * CallBackURL and does NOT reach the C2B confirmation URL -- which is why
     * MpesaPaymentsController::stkResponse settles bookings straight from
     * CallbackMetadata rather than through C2bPaymentRecorder. Waiting here for
     * a confirmation that never arrives would mean the passenger pays and is
     * never credited. (A MANUAL paybill payment does arrive as a C2B
     * confirmation, and settleFromConfirmation handles that one.)
     *
     * Both paths converge on an `mpesas` row keyed by TransID, so the unique
     * `wallet_transactions.mpesa_id` still means one payment credits once
     * however it reaches us.
     *
     * @param  array<string, mixed>  $callback  the decoded Body.stkCallback
     */
    public function applyRailVerdict(string $nonce, array $callback): ?WalletTopUp
    {
        $attempt = WalletTopUp::where('callback_nonce', $nonce)->first();

        if ($attempt === null || $attempt->isSettled() || $attempt->status === WalletTopUpStatus::Completed) {
            return $attempt;
        }

        $resultCode = (string) ($callback['ResultCode'] ?? '');
        $description = $callback['ResultDesc'] ?? null;

        // Daraja's documented codes, as recorded on DarajaClient::stkQuery:
        // 0 paid, 1032 cancelled by the customer, 1037 timeout/unreachable.
        if ($resultCode === '0') {
            $this->creditFromStkCallback($attempt, (array) ($callback['CallbackMetadata']['Item'] ?? []));

            return $attempt->refresh();
        }

        // The raw rail text is for US, never for the passenger: see failureCopy.
        Log::info('wallet top-up: rail refused an attempt', [
            'top_up_id' => $attempt->id,
            'result_code' => $resultCode,
            'result_desc' => is_string($description) ? mb_substr($description, 0, 200) : null,
        ]);

        /**
         * 1037 IS NOT A FAILURE, AND MUST NOT BE WRITTEN AS ONE.
         *
         * `timed_out` means "may still settle" here but is terminal in the app,
         * which shows 'Top-up did not go through' AND clears the idempotency key
         * -- so Try again mints a new key, a second prompt goes out, and if the
         * first payment lands the passenger is charged twice for a top-up they
         * were told had failed. Left pending, the app's two-minute poll ends in
         * its own 'Still waiting for M-Pesa' phase, which says exactly that, and
         * expireStaleAttempts stays the only writer of timed_out.
         */
        if ($resultCode === '1037') {
            return $attempt;
        }

        $verdict = $resultCode === '1032'
            ? WalletTopUpStatus::Cancelled
            : WalletTopUpStatus::Failed;

        /**
         * A FAILURE VERDICT MUST NOT STRAND A PAYMENT WE HAVE EVIDENCE OF.
         *
         * A `rail_receipt` means an earlier success callback named a real
         * M-Pesa receipt and only the stkQuery verification was unavailable.
         * Closing the attempt takes it out of recoverPendingStkAttempts' net and
         * strands the money -- and this endpoint is UNAUTHENTICATED, so anyone
         * holding the nonce could post a 1032 to cause it deliberately. Left
         * pending, which is both recoverable and honest about what we know.
         */
        $updated = WalletTopUp::whereKey($attempt->id)->whereNull('wallet_transaction_id')->whereNull('rail_receipt')
            ->where('status', '!=', WalletTopUpStatus::Completed->value)
            ->update(['status' => $verdict->value, 'failure_reason' => $this->failureCopy($resultCode)]);
        $attempt->refresh();
        if ($updated === 0 && $attempt->rail_receipt !== null && ! $attempt->isSettled()) {
            Log::warning('wallet top-up: failure verdict ignored for an attempt holding a receipt', [
                'top_up_id' => $attempt->id,
                'result_code' => $resultCode,
            ]);

        }

        return $attempt;
    }

    /**
     * What the passenger reads. Never Safaricom's own ResultDesc: "DS timeout
     * user cannot be reached" is not copy, and every other refusal in the wallet
     * goes through WalletRefusal for exactly this reason.
     */
    private function failureCopy(string $resultCode): string
    {
        return $resultCode === '1032'
            ? 'You cancelled the M-Pesa prompt. No money left your account.'
            : 'M-Pesa could not complete the payment. No money left your account.';
    }

    /**
     * Turn a successful STK callback into money, having first checked it is real.
     *
     * VERIFIED WITH stkQuery BEFORE ANYTHING MOVES. The callback endpoint is
     * unauthenticated -- Safaricom presents no credential -- so a forged POST
     * naming an invented MpesaReceiptNumber would otherwise mint an `mpesas`
     * row and credit a wallet with money that never existed. Daraja's query
     * answers over an authenticated channel and cannot be spoofed: the pattern
     * DarajaClient already states in as many words, "Webhook = speed; this =
     * verification."
     *
     * The claimed receipt is PERSISTED BEFORE verifying. An STK payment reaches
     * us only through this callback, so when stkQuery is briefly unreachable
     * the receipt is the only trace that money may exist -- discarding it would
     * leave recoverPendingStkAttempts() nothing to work from.
     *
     * @param  array<int, mixed>  $items  CallbackMetadata.Item
     */
    private function creditFromStkCallback(WalletTopUp $attempt, array $items): void
    {
        $metadata = $this->readCallbackItems($items);
        $receipt = trim((string) ($metadata['MpesaReceiptNumber'] ?? ''));
        $paidAt = $this->callbackTime($metadata['TransactionDate'] ?? null);

        if ($receipt !== '') {
            WalletTopUp::whereKey($attempt->id)->whereNull('rail_receipt')->whereNull('wallet_transaction_id')
                ->where('status', '!=', WalletTopUpStatus::Completed->value)
                ->update(['rail_receipt' => $receipt, 'rail_paid_at' => $paidAt]);
        }
        $attempt->refresh();
        if ($attempt->isSettled() || $attempt->status === WalletTopUpStatus::Completed) {
            return;
        }

        $claimed = isset($metadata['Amount'])
            ? (int) round(((float) $metadata['Amount']) * Shillings::PER_SHILLING)
            : null;

        if ($claimed !== null && $claimed !== (int) $attempt->amount_cents) {
            // Logged, never obeyed. THE AMOUNT CREDITED IS THE ATTEMPT'S: an
            // STK prompt charges exactly what was requested -- the payer cannot
            // edit it, unlike a manual paybill -- so the figure we sent is
            // authoritative and a forged callback cannot inflate it.
            Log::warning('wallet top-up: callback amount disagrees with the prompt', [
                'top_up_id' => $attempt->id,
                'prompted_cents' => (int) $attempt->amount_cents,
                'callback_cents' => $claimed,
            ]);
        }

        if (! $this->stkPaymentIsReal($attempt)) {
            // Preserve current status and stored receipt. Recovery also checks
            // receipt-bearing failed attempts after a late success callback.
            Log::warning('wallet top-up: success callback not verified, left for the recovery sweep', [
                'top_up_id' => $attempt->id,
                'receipt' => $receipt,
            ]);

            return;
        }

        $this->creditVerifiedStk($attempt, $receipt, $paidAt, 'stk_callback');
    }

    /**
     * Credit an attempt whose payment Daraja has confirmed.
     *
     * Wallet -> attempt is the same lock order as manual settlement. The
     * existing unique ledger reference binds credit to the attempt even when
     * callback and recovery know different receipt spellings.
     *
     * @return bool Whether this call completed or repaired an unsettled attempt.
     */
    private function creditVerifiedStk(WalletTopUp $attempt, string $receipt, ?Carbon $paidAt, string $via): bool
    {
        return DB::transaction(function () use ($attempt, $receipt, $paidAt, $via): bool {
            $wallet = Wallet::whereKey($attempt->wallet_id)->lockForUpdate()->firstOrFail();
            $fresh = WalletTopUp::whereKey($attempt->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return false;
            }
            // The provider verified the pre-HTTP initiation, not a changed row.
            if ((int) $fresh->wallet_id !== (int) $wallet->id || $fresh->rail !== WalletTopUpRail::Mpesa
                || $fresh->rail !== $attempt->rail || $fresh->rail_reference !== $attempt->rail_reference
                || (int) $fresh->amount_cents !== (int) $attempt->amount_cents) {
                throw new LogicException('Verified wallet initiation changed before settlement.');
            }
            if ($fresh->isSettled()) {
                $entry = WalletTransaction::find($fresh->wallet_transaction_id);
                if ($entry === null || (int) $entry->mpesa_id !== (int) $fresh->mpesa_id) {
                    throw new LogicException('Settled wallet attempt needs reconciliation.');
                }
                $this->checkedPayment($entry, $wallet, (int) $fresh->amount_cents);

                return false;
            }
            if ($fresh->status === WalletTopUpStatus::Completed) {
                throw new LogicException('Completed wallet attempt has no settlement link.');
            }
            if (($recorded = $this->recordedCredit($fresh, $wallet, true)) !== null) {
                $this->markSettled($fresh, $recorded['payment'], $recorded['entry']);

                return true;
            }
            $transId = $receipt !== '' ? $receipt : (trim((string) $fresh->rail_receipt) ?: 'stk-'.$fresh->rail_reference);
            if (trim($transId) === '' || trim($transId) === 'stk-') {
                throw new LogicException('Verified wallet initiation has no payment identity.');
            }
            $mpesa = Mpesa::withoutGlobalScopes()->firstOrCreate(
                ['TransID' => $transId],
                [
                    'MSISDN' => (string) ($fresh->phone ?? ''),
                    'TransAmount' => (string) Shillings::toShillings((int) $fresh->amount_cents),
                    'TransTime' => $paidAt ?? $fresh->rail_paid_at ?? Carbon::now(), 'FirstName' => '',
                    'BillRefNumber' => (string) $wallet->account_no,
                ],
            );
            // A receipt already credited without this attempt's exact link is
            // conflicting evidence, not permission to reassign that credit.
            if (WalletTransaction::where('mpesa_id', $mpesa->id)->exists()) {
                throw new LogicException('Wallet payment already has an unrelated credit.');
            }
            $entry = $this->wallet->credit(
                (int) $wallet->user_id, (int) $fresh->amount_cents, WalletEntryKind::TopUp, 'topup:attempt:'.$fresh->id,
                [
                    'title' => 'Top-up · M-Pesa', 'detail' => str_starts_with($transId, 'stk-') ? null : $transId,
                    'mpesa_id' => $mpesa->id,
                    'meta' => ['trans_id' => $transId, 'top_up_id' => $fresh->id, 'via' => $via],
                ],
            );
            $this->checkedPayment($entry, $wallet, (int) $fresh->amount_cents);
            $this->markSettled($fresh, $mpesa, $entry);

            return true;
        });
    }

    /**
     * Finish STK top-ups whose callback never arrived, or never verified.
     *
     * NECESSARY, NOT A NICETY. An STK payment reaches us through exactly one
     * path -- its callback -- so without this a lost callback, or a stkQuery
     * that was briefly unreachable when the callback landed, means the
     * passenger paid and is never credited. Nothing would even notice:
     * wallet:reconcile only sees money that reached the ledger.
     *
     * This is the wallet's equivalent of ReconcileMpesaPayments, which exists
     * for precisely the same reason on the booking side.
     *
     * Covers pending/timed_out and failed/cancelled attempts with a later
     * receipt. A failed verification must not strand that evidence of payment.
     *
     * @return array{recovered: int, failures: int} failures are LOGGED and counted, never fatal
     */
    public function recoverPendingStkAttempts(int $lookbackHours = 48): array
    {
        $attempts = WalletTopUp::with('wallet')
            ->whereNull('wallet_transaction_id')
            ->where('rail', WalletTopUpRail::Mpesa->value)
            ->where(fn (Builder $query) => $query->whereIn('status', [WalletTopUpStatus::Pending->value, WalletTopUpStatus::TimedOut->value])
                ->orWhere(fn (Builder $query) => $query->whereNotNull('rail_receipt')
                    ->whereIn('status', [WalletTopUpStatus::Failed->value, WalletTopUpStatus::Cancelled->value])))
            ->whereNotNull('rail_reference')
            // Bounded so an unattended run cannot walk the whole table, the
            // same reason AttributeCoopSettlements carries a window.
            ->where('created_at', '>=', Carbon::now()->subHours($lookbackHours))
            ->orderBy('id')
            ->get();

        $recovered = 0;

        $failures = 0;

        foreach ($attempts as $attempt) {
            if ($attempt->wallet === null) {
                continue;
            }

            /**
             * PER-ATTEMPT ISOLATION. Without this one un-creditable attempt
             * aborts the whole run and strands every LATER passenger's lost
             * payment -- permanently, because the sweep is the only path an STK
             * payment has to us and nothing else looks for it.
             *
             * Reproducible: passenger A's balance has since passed
             * max_balance, credit() throws, the exception escapes the loop and
             * the command, and passenger B is never reached. ReconcileMpesaPayments
             * isolates per row for exactly this reason; this did not.
             */
            try {
                $recovered += $this->recoverOne($attempt) ? 1 : 0;
            } catch (\Throwable $e) {
                $failures++;

                Log::error('wallet top-up: recovery failed for one attempt, continuing', [
                    'top_up_id' => $attempt->id,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($failures > 0) {
            // Surfaced rather than swallowed: a stuck attempt is a passenger
            // who paid and is not credited, and a silent skip looks identical
            // to there being nothing to do.
            Log::warning('wallet top-up: '.$failures.' attempt(s) could not be recovered', [
                'failures' => $failures,
                'recovered' => $recovered,
            ]);
        }

        return ['recovered' => $recovered, 'failures' => $failures];
    }

    /**
     * Re-ask Daraja about one attempt and credit it if it really was paid.
     *
     * @return bool Whether an unsettled attempt was completed or its exact old credit linked.
     */
    private function recoverOne(WalletTopUp $attempt): bool
    {

        $answer = $this->darajaClient()?->stkQuery((string) $attempt->rail_reference);

        if (! is_array($answer)) {
            // No answer is not a no. Leave it for the next run.
            return false;
        }

        $code = (string) ($answer['ResultCode'] ?? '');

        if ($code !== '0') {
            /**
             * ONLY AN AUTHORITATIVE CODE MAY CLOSE A ROW. stkQuery returns
             * `$res->json()` for a 4xx, so an expired token arrives as a good
             * ARRAY with no ResultCode -- a silence, and a silence is never a
             * refusal. 1037 is not authoritative either: nobody answered the
             * prompt, which says nothing about where the money is.
             */
            if ($code === '' || $code === '1037') {
                return false;
            }

            WalletTopUp::whereKey($attempt->id)->whereNull('wallet_transaction_id')->whereNull('rail_receipt')
                ->where('status', WalletTopUpStatus::Pending->value)
                ->where('wallet_id', $attempt->wallet_id)->where('rail', $attempt->rail->value)
                ->where('rail_reference', $attempt->rail_reference)
                ->update([
                    'status' => ($code === '1032' ? WalletTopUpStatus::Cancelled : WalletTopUpStatus::Failed)->value,
                    'failure_reason' => $this->failureCopy($code),
                ]);

            return false;
        }

        $receipt = trim((string) ($answer['MpesaReceiptNumber'] ?? $attempt->rail_receipt ?? ''));

        return $this->creditVerifiedStk($attempt, $receipt, $attempt->rail_paid_at, 'stk_recovery');

    }

    /**
     * Ask Daraja whether this checkout was really paid.
     *
     * Fails CLOSED: no answer means no credit. An unreachable Daraja is a
     * delay; a credit granted on an unverified callback is money the platform
     * never received.
     */
    private function stkPaymentIsReal(WalletTopUp $attempt): bool
    {
        $reference = (string) $attempt->rail_reference;

        if ($reference === '') {
            return false;
        }

        $answer = $this->darajaClient()?->stkQuery($reference);

        return is_array($answer) && ((string) ($answer['ResultCode'] ?? '')) === '0';
    }

    /**
     * CallbackMetadata.Item is a LIST of {Name, Value}, not a map.
     *
     * @param  array<int, mixed>  $items
     * @return array<string, mixed>
     */
    private function readCallbackItems(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            $item = (array) $item;
            $name = $item['Name'] ?? null;

            if (is_string($name) && $name !== '') {
                $out[$name] = $item['Value'] ?? null;
            }
        }

        return $out;
    }

    /** Daraja sends TransactionDate as YmdHis. */
    private function callbackTime(mixed $raw): Carbon
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return Carbon::now();
        }

        try {
            return Carbon::createFromFormat('YmdHis', $value) ?: Carbon::now();
        } catch (\Throwable) {
            // Never throws on an unparsable date: an unusable TransTime is
            // exactly what lost 52 payments on the legacy backend.
            return Carbon::now();
        }
    }

    /** One attempt, scoped to its owner. */
    public function find(int $userId, int $id): ?WalletTopUp
    {
        $walletId = Wallet::where('user_id', $userId)->value('id');

        if ($walletId === null) {
            return null;
        }

        return WalletTopUp::with('transaction')->where('wallet_id', $walletId)->whereKey($id)->first();
    }

    /** @return Builder<WalletTopUp> */
    public function historyQuery(int $userId)
    {
        $walletId = Wallet::where('user_id', $userId)->value('id');

        return WalletTopUp::query()->where('wallet_id', $walletId ?? 0);
    }

    private function assertAmountIsAllowed(int $shillings): void
    {
        $min = (int) config('wallet.limits.min_top_up');
        $max = (int) config('wallet.limits.max_top_up');

        if ($shillings < $min || $shillings > $max) {
            throw WalletRefusal::topUpOutOfRange($min, $max);
        }
    }

    /**
     * Refuse before prompting if the money could not be held.
     *
     * Checked here as well as in WalletService::credit because the alternative
     * is taking a passenger's money and then refusing to hold it -- the credit
     * would throw with the cash already gone from their M-Pesa.
     */
    private function assertRoomOnBalance(Wallet $wallet, int $shillings): void
    {
        $maxShillings = (int) config('wallet.limits.max_balance');
        $after = (int) $wallet->balance_cents + Shillings::toCents($shillings);

        if ($after > Shillings::toCents($maxShillings)) {
            throw WalletRefusal::wouldExceedMaxBalance($maxShillings);
        }
    }

    private function phoneOnFile(int $userId): ?string
    {
        return DB::table('users')->where('id', $userId)->value('phone');
    }
}
