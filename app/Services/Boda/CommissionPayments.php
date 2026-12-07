<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Events\Boda\BodaCommissionPaymentChanged;
use App\Models\Boda\BodaCommissionPayment;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\User;
use App\Services\Mpesa\DarajaClient;
use App\Services\Platform\PlatformEvent;
use App\Services\Platform\PlatformNotifier;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Riders paying Komiut's fee by M-Pesa prompt, to the brand's own shortcode.
 *
 * Money moves only on a payment Daraja confirms over its authenticated query
 * (stkQuery), never on a callback body. Settling writes one +commission_payment
 * ledger entry per payment, and RiderLedger::settle pays the oldest owed day
 * first; anything beyond what is owed stays as credit. Lock order: rider money
 * lock, then the payment row. No HTTP runs under either.
 */
final class CommissionPayments
{
    /** Daraja ResultCode -> the app's failure code. 1037 (no answer) is not a failure. */
    private const FAILURES = ['1032' => 'cancelled', '1' => 'not_enough_money', '2001' => 'wrong_pin', '1001' => 'phone_busy'];

    /**
     * stkQuery answers that close a payment. Anything else (4999 "still processing",
     * 1037, gateway noise) is asked again later: closing on those lost money before.
     */
    private const FINAL_QUERY_CODES = ['1032', '1', '2001'];

    /** Seconds one recovery run may spend asking Daraja; the next run carries on. */
    private const RECOVERY_BUDGET_SECONDS = 40;

    /** A prompt's own transaction is paid while it is on the phone; this much clock slack either side. */
    private const PROMPT_WINDOW_SLACK_MINUTES = 5;

    /** failure on a prompt closed because its money already sits on another payment: never settles. */
    private const DUPLICATE = 'duplicate';

    /** A kept confirmation not yet routed: recovery routes it again. Not a support reason. */
    public const UNROUTED = 'unrouted';

    /** Minutes a confirmation may stay unrouted before support is alerted. */
    private const UNROUTED_ALERT_MINUTES = 5;

    public function __construct(private readonly RiderLedger $ledger) {}

    public function shortCode(string $brand): ?string
    {
        $code = trim((string) config("boda.commission_payments.brands.{$brand}.short_code"));

        return $code !== '' ? $code : null;
    }

    /** A client on the brand's own shortcode, or null while it is not provisioned. */
    public function client(string $brand): ?DarajaClient
    {
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        $shortCode = $this->shortCode($brand);
        foreach (['consumer_key', 'consumer_secret', 'pass_key'] as $key) {
            if (trim((string) ($c[$key] ?? '')) === '') {
                return null;
            }
        }

        return $shortCode === null ? null : new DarajaClient(
            (string) $c['consumer_key'], (string) $c['consumer_secret'], $shortCode, (string) $c['pass_key'],
            (bool) config('boda.commission_payments.live', true),
        );
    }

    /**
     * Whether the fee is collected in the app for this brand: the switch is on and
     * riders have a way to pay (a complete prompt setup, or Paybill). Off, the app
     * shows no fee screens and nobody is blocked for owing.
     */
    public static function gateOn(string $brand): bool
    {
        if (! config('boda.commission_cap_enabled', false)) {
            return false;
        }
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        $set = fn (string $k): bool => trim((string) ($c[$k] ?? '')) !== '';
        $stk = $set('short_code') && $set('consumer_key') && $set('consumer_secret') && $set('pass_key');
        $paybill = ($set('paybill_short_code') || $set('short_code')) && self::usableSecret($c['c2b_secret'] ?? null) !== null;

        return $stk || $paybill;
    }

    /** What the rider types as the account on a Paybill payment. */
    public static function account(BodaRider $rider): string
    {
        return 'BR'.$rider->id;
    }

    /**
     * A prompt's own account. Safaricom may also send a C2B confirmation for a
     * prompt paid to the same shortcode: this names the payment, so both land on one row.
     */
    public static function promptAccount(BodaCommissionPayment $payment): string
    {
        return 'KP'.$payment->id;
    }

    /** The payment id in a prompt's account, or null. */
    public static function paymentIdFromAccount(string $typed): ?int
    {
        $ref = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $typed));

        return preg_match('/^KP0*([1-9]\d{0,11})$/', $ref, $m) === 1 ? (int) $m[1] : null;
    }

    /** The secret only if the route can carry it: [A-Za-z0-9_-]{32,128}. */
    private static function usableSecret(mixed $secret): ?string
    {
        $secret = trim((string) $secret);

        return preg_match('/^[A-Za-z0-9_-]{32,128}$/', $secret) === 1 ? $secret : null;
    }

    /** The rider id in a Paybill account as typed: "BR12", "br 12", "BR-012". */
    public static function riderIdFromAccount(string $typed): ?int
    {
        $ref = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $typed));

        return preg_match('/^BR0*([1-9]\d{0,11})$/', $ref, $m) === 1 ? (int) $m[1] : null;
    }

    /** The shortcode riders pay to by hand; the prompt's own unless set apart. */
    public function paybillShortCode(string $brand): ?string
    {
        $code = trim((string) config("boda.commission_payments.brands.{$brand}.paybill_short_code"));

        return $code !== '' ? $code : $this->shortCode($brand);
    }

    /**
     * Shortcodes whose confirmations this brand credits, without leading zeros:
     * the Paybill, the prompt's own, and earlier Paybills still registered to its URL.
     *
     * @return list<string>
     */
    public function paybillShortCodes(string $brand): array
    {
        $previous = config("boda.commission_payments.brands.{$brand}.previous_paybill_short_codes");
        $codes = [$this->paybillShortCode($brand), $this->shortCode($brand), ...(is_array($previous) ? $previous : explode(',', (string) $previous))];

        return array_values(array_unique(array_filter(array_map(fn ($c): string => ltrim(trim((string) $c), '0'), $codes), fn (string $c): bool => $c !== '')));
    }

    private function c2bSecret(string $brand): ?string
    {
        return self::usableSecret(config("boda.commission_payments.brands.{$brand}.c2b_secret"));
    }

    /** me.commission.paybill: null until the brand takes Paybill payments. */
    public function paybill(BodaRider $rider): ?array
    {
        $code = $this->paybillShortCode((string) $rider->brand);

        return $code !== null && $this->c2bSecret((string) $rider->brand) !== null
            ? ['business_number' => $code, 'account' => self::account($rider)]
            : null;
    }

    /** Which brand's C2B confirmation URL this secret belongs to, or null. */
    public function brandForC2bSecret(string $candidate): ?string
    {
        $match = null;
        foreach (array_keys((array) config('boda.commission_payments.brands', [])) as $brand) {
            $secret = $this->c2bSecret((string) $brand);
            if ($secret !== null && hash_equals($secret, $candidate)) {
                $match = (string) $brand;
            }
        }

        return $match;
    }

    public function c2bConfirmationUrl(string $brand): ?string
    {
        $secret = $this->c2bSecret($brand);

        return $secret === null ? null : url('/api/boda/commission/c2b/'.$secret.'/confirmation');
    }

    public function c2bValidationUrl(string $brand): ?string
    {
        $secret = $this->c2bSecret($brand);

        return $secret === null ? null : url('/api/boda/commission/c2b/'.$secret.'/validation');
    }

    /**
     * Safaricom's C2B confirmation of a payment to the brand's shortcode, already
     * authenticated by the secret in its URL. Every confirmation is kept first
     * (one row per TransID), then routed: a prompt's own (KP<id>) onto that
     * prompt's row, a hand payment (BR<rider id>) onto one Paybill row. Anything
     * else stays kept for support. A repeat re-runs the routing, never credits twice.
     *
     * @param  array<string, mixed>  $fields
     * @return string settled|duplicate|unmatched|wrong_shortcode|invalid
     */
    public function recordPaybill(string $brand, array $fields): string
    {
        $transId = self::transId($fields);
        if ($transId === null || CommissionPolicy::cents((float) ($fields['TransAmount'] ?? 0)) <= 0) {
            Log::warning('boda paybill: confirmation without a usable TransID or amount', ['brand' => $brand, 'trans_id' => $transId]);

            return 'invalid';
        }
        $wrongCode = ! in_array(ltrim(trim((string) ($fields['BusinessShortCode'] ?? '')), '0'), $this->paybillShortCodes($brand), true);
        $row = $this->keep($brand, $fields, $wrongCode ? 'wrong_shortcode' : self::UNROUTED);
        if ($wrongCode) {
            Log::warning('boda paybill: confirmation for another shortcode, kept', ['brand' => $brand, 'trans_id' => $transId]);
            if ($row !== null && $row->payment_id === null) {
                $this->alertKept($row, 'wrong_shortcode');
            }

            return 'wrong_shortcode';
        }

        return $this->route($row, null);
    }

    /**
     * Keep a confirmation whole: one row per TransID, the first copy wins. $brand
     * is '' when it came on a URL no brand's secret matches. A row to route is kept
     * as unrouted, so one whose routing never finished is still seen and retried.
     *
     * @param  array<string, mixed>  $fields
     */
    public function keep(string $brand, array $fields, ?string $reason): ?object
    {
        $transId = self::transId($fields);
        if ($transId === null) {
            Log::error('boda paybill: confirmation without a usable TransID not kept', ['brand' => $brand, 'reason' => $reason]);

            return null;
        }
        DB::table('boda_paybill_confirmations')->insertOrIgnore([
            'brand' => $brand, 'reason' => $reason, 'trans_id' => $transId,
            'account' => mb_substr(trim((string) ($fields['BillRefNumber'] ?? '')), 0, 64),
            'amount_cents' => max(0, CommissionPolicy::cents((float) ($fields['TransAmount'] ?? 0))),
            'msisdn' => mb_substr((string) ($fields['MSISDN'] ?? ''), 0, 128) ?: null,
            'short_code' => mb_substr(trim((string) ($fields['BusinessShortCode'] ?? '')), 0, 16) ?: null,
            'paid_at' => $this->timeOrNull($fields['TransTime'] ?? null), 'payload' => json_encode($fields),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($reason !== null && $reason !== self::UNROUTED) {
            // The account is often a phone number or ID: support reads it from the table.
            Log::warning('boda paybill: payment kept for support', ['brand' => $brand, 'trans_id' => $transId, 'reason' => $reason]);
        }

        return DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->first();
    }

    /**
     * Support attaching a kept payment to the rider who made it. Goes through the
     * same routing as Safaricom's own delivery: a prompt's transaction still lands
     * only on that prompt. $asNew books it as the rider's own Paybill payment, never
     * a prompt's (support has checked the statement); $anyShortCode takes a payment
     * to an unlisted shortcode that came on this brand's own secret URL.
     */
    public function matchPaybill(string $transId, BodaRider $rider, bool $asNew = false, bool $anyShortCode = false): BodaCommissionPayment|string
    {
        $row = DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper(trim($transId)))->first();
        if ($row === null) {
            return 'not_found';
        }
        $brand = (string) $rider->brand;
        $codeOk = in_array(ltrim(trim((string) $row->short_code), '0'), $this->paybillShortCodes($brand), true)
            || ($anyShortCode && (string) $row->brand === $brand);
        if (((string) $row->brand !== '' && (string) $row->brand !== $brand) || ! $codeOk || (int) $row->amount_cents <= 0) {
            return 'other_brand';
        }
        if ($row->payment_id !== null && BodaCommissionPayment::whereKey($row->payment_id)->whereNotNull('ledger_id')->exists()) {
            return 'already_matched';
        }
        $promptId = self::paymentIdFromAccount((string) $row->account);
        if ($asNew && $promptId !== null
            && BodaCommissionPayment::whereKey($promptId)->where('via', BodaCommissionPayment::STK)->whereNull('mpesa_receipt')->exists()) {
            // Until the prompt's own receipt is known, this may be that very transaction.
            return 'prompt_receipt_unknown';
        }
        if ((string) $row->brand === '') {
            DB::table('boda_paybill_confirmations')->where('id', $row->id)->where('brand', '')->update(['brand' => $brand, 'updated_at' => now()]);
            $row = DB::table('boda_paybill_confirmations')->where('id', $row->id)->first();
        }

        $outcome = $this->route($row, $rider, $asNew);
        $paymentId = DB::table('boda_paybill_confirmations')->where('id', $row->id)->value('payment_id');
        if ($paymentId === null) {
            return $outcome;
        }
        $payment = BodaCommissionPayment::findOrFail($paymentId);

        return (int) $payment->rider_id === (int) $rider->id ? $payment : 'other_rider';
    }

    /**
     * Route a kept confirmation to the one payment row it belongs to and settle it.
     * Re-entrant: a link already made is followed, never made again. $forRider is
     * support naming the rider (match-paybill); null is Safaricom's delivery.
     */
    private function route(object $row, ?BodaRider $forRider, bool $asNew = false): string
    {
        if ($row->payment_id === null) {
            $linked = $this->link($row, $forRider, $asNew);
            if (is_string($linked)) {
                return $linked;
            }
        }
        $payment = BodaCommissionPayment::find((int) DB::table('boda_paybill_confirmations')->where('id', $row->id)->value('payment_id'));
        if ($payment === null) {
            return 'unmatched';
        }
        if ($payment->isSettled()) {
            return 'duplicate';
        }

        // Safaricom's confirmation is the proof the money arrived.
        return $this->settle($payment, (string) $row->trans_id, $row->paid_at !== null ? Carbon::parse((string) $row->paid_at, 'UTC') : null,
            $payment->via === BodaCommissionPayment::STK ? 'stk_c2b' : 'paybill') ? 'settled' : 'duplicate';
    }

    /** Links the confirmation to its payment row (made here if need be), or says why not. */
    private function link(object $row, ?BodaRider $forRider, bool $asNew = false): ?string
    {
        $asNew = $asNew && $forRider !== null;
        $prompt = $asNew ? null : $this->promptFor($row);
        $promptId = self::paymentIdFromAccount((string) $row->account);
        if (! $asNew && $prompt === null && $promptId !== null && $row->paid_at === null
            && BodaCommissionPayment::whereKey($promptId)->where('via', BodaCommissionPayment::STK)->exists()) {
            // No TransTime: can't tell the prompt's own transaction from a new one.
            $this->markKept($row, 'prompt_mismatch');

            return 'unmatched';
        }
        $riderId = $prompt !== null ? (int) $prompt->rider_id : ($forRider?->id ?? self::riderIdFromAccount((string) $row->account));
        $rider = $riderId === null ? null : BodaRider::whereKey($riderId)->where('brand', (string) $row->brand)->first();
        if ($rider === null) {
            $this->markKept($row, $promptId !== null ? 'prompt_mismatch' : 'no_rider');

            return 'unmatched';
        }
        if ($forRider !== null && (int) $forRider->id !== (int) $rider->id) {
            return 'other_rider';
        }

        return DB::transaction(function () use ($row, $rider, $prompt): ?string {
            $this->ledger->lockRider((int) $rider->id);
            $fresh = DB::table('boda_paybill_confirmations')->where('id', $row->id)->lockForUpdate()->first();
            if ($fresh->payment_id !== null) {
                return null;
            }
            $transId = (string) $fresh->trans_id;
            if ($prompt !== null) {
                $p = BodaCommissionPayment::whereKey($prompt->id)->lockForUpdate()->first();
                if ($p->failure === self::DUPLICATE) {
                    $this->markKept($fresh, 'prompt_mismatch');

                    return 'unmatched';
                }
                if ($p->mpesa_receipt === null && $p->ledger_id !== null) {
                    // Settled on stkQuery alone: nothing proves this transaction is the prompt's own.
                    $this->markKept($fresh, 'prompt_settled_unverified');

                    return 'unmatched';
                }
                if ($p->mpesa_receipt !== null && $p->mpesa_receipt !== $transId) {
                    // The prompt was paid by another transaction: this one is a second payment.
                    $this->markKept($fresh, 'second_payment');

                    return 'unmatched';
                }
                if (BodaCommissionPayment::where('mpesa_receipt', $transId)->whereKeyNot($p->id)->exists()) {
                    Log::error('boda paybill: a prompt\'s transaction already sits on another payment', ['payment_id' => $p->id, 'trans_id' => $transId]);
                    $this->markKept($fresh, 'prompt_mismatch');

                    return 'unmatched';
                }
                if ($p->mpesa_receipt === null) {
                    $p->forceFill(['mpesa_receipt' => $transId, 'paid_at' => $p->paid_at ?? $fresh->paid_at])->save();
                }
                $paymentId = $p->id;
            } else {
                $existing = BodaCommissionPayment::where('mpesa_receipt', $transId)->first();
                if ($existing !== null) {
                    if ($existing->via !== BodaCommissionPayment::PAYBILL || (int) $existing->rider_id !== (int) $rider->id) {
                        Log::error('boda paybill: TransID already on another payment', ['payment_id' => $existing->id, 'trans_id' => $transId]);
                        $this->markKept($fresh, 'prompt_mismatch');

                        return 'unmatched';
                    }
                    $paymentId = $existing->id;
                } else {
                    $paymentId = BodaCommissionPayment::create([
                        'brand' => $rider->brand, 'rider_id' => $rider->id, 'amount_cents' => (int) $fresh->amount_cents,
                        'phone' => Phone::msisdn((string) $fresh->msisdn), 'via' => BodaCommissionPayment::PAYBILL,
                        'status' => BodaCommissionPayment::PENDING, 'short_code' => $fresh->short_code,
                        'mpesa_receipt' => $transId, 'paid_at' => $fresh->paid_at,
                    ])->id;
                }
            }
            DB::table('boda_paybill_confirmations')->where('id', $fresh->id)
                ->update(['payment_id' => $paymentId, 'reason' => null, 'updated_at' => now()]);

            return null;
        });
    }

    /**
     * The prompt whose own transaction this is: account KP<id>, same brand,
     * shortcode and amount, paid while that prompt was on the phone. A KP account
     * reused later, or typed on another shortcode, is a new payment, never this prompt's.
     */
    private function promptFor(object $row): ?BodaCommissionPayment
    {
        $id = self::paymentIdFromAccount((string) $row->account);
        if ($id === null || $row->paid_at === null) {
            return null;
        }
        $p = BodaCommissionPayment::whereKey($id)->where('brand', (string) $row->brand)->where('via', BodaCommissionPayment::STK)->first();
        $code = ltrim(trim((string) $p?->short_code), '0');
        if ($p === null || (int) $p->amount_cents !== (int) $row->amount_cents || $code === '' || $code !== ltrim(trim((string) $row->short_code), '0')) {
            return null;
        }
        $paidAt = Carbon::parse((string) $row->paid_at, 'UTC');
        $slack = self::PROMPT_WINDOW_SLACK_MINUTES;

        return $paidAt->betweenIncluded($p->created_at->copy()->subMinutes($slack), $p->created_at->copy()->addSeconds(self::promptSeconds())->addMinutes($slack))
            ? $p : null;
    }

    private function markKept(object $row, string $reason): void
    {
        if (DB::table('boda_paybill_confirmations')->where('id', $row->id)->whereNull('payment_id')->update(['reason' => $reason, 'updated_at' => now()]) > 0) {
            Log::warning('boda paybill: payment kept for support', ['brand' => $row->brand, 'trans_id' => $row->trans_id, 'reason' => $reason]);
            $this->alertKept($row, $reason);
        }
    }

    /** Support hears of every payment nothing credited, once per transaction. Sent after commit. */
    private function alertKept(object $row, string $reason): void
    {
        $brand = (string) $row->brand;
        $transId = (string) $row->trans_id;
        $amount = CommissionPolicy::kes((int) $row->amount_cents);
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.kept',
            severity: 'high',
            class: 'alert',
            title: 'Boda fee payment not credited',
            summary: "M-Pesa {$transId} (KES {$amount}) was kept, not credited: {$reason}. Check the statement, then boda:match-paybill.",
            brand: $brand !== '' ? $brand : null,
            subject: ['type' => 'boda_paybill', 'id' => $transId],
            data: ['trans_id' => $transId, 'reason' => $reason, 'amount' => $amount],
            dedupeKey: 'boda.paybill.kept:'.$transId,
            windowMinutes: 1440,
        ));
    }

    private function alert(PlatformEvent $event): void
    {
        DB::afterCommit(function () use ($event): void {
            try {
                app(PlatformNotifier::class)->dispatch($event);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** @param  array<string, mixed>  $fields */
    private static function transId(array $fields): ?string
    {
        $id = strtoupper(trim((string) ($fields['TransID'] ?? '')));

        return preg_match('/^[A-Z0-9]{1,32}$/', $id) === 1 ? $id : null;
    }

    /**
     * Send a prompt for $shillings (whole) to $phone or the rider's own phone.
     * 202 {payment}; refusals: nothing_owed, amount_above_owed, payment_pending, mpesa_unavailable.
     */
    public function start(BodaRider $rider, int $shillings, ?string $phone, string $idempotencyKey): DispatchResult
    {
        $existing = BodaCommissionPayment::where('rider_id', $rider->id)->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            // A retry replays the first answer: a prompt M-Pesa refused stays a 503.
            return $this->neverSent($existing)
                ? DispatchResult::refused(503, 'M-Pesa could not send the prompt. Try again in a moment.', 'mpesa_unavailable', ['payment' => $this->view($existing)])
                : DispatchResult::ok(['payment' => $this->view($existing)], 202);
        }

        $msisdn = Phone::msisdn($phone ?? (string) User::whereKey($rider->user_id)->value('phone'));
        if ($msisdn === null) {
            return DispatchResult::refused(422, 'Enter a Safaricom number to send the M-Pesa prompt to.', 'phone_invalid');
        }

        $result = DB::transaction(function () use ($rider, $shillings, $msisdn, $idempotencyKey): DispatchResult|BodaCommissionPayment {
            $this->ledger->lockRider((int) $rider->id);
            $pending = BodaCommissionPayment::where('rider_id', $rider->id)->where('via', BodaCommissionPayment::STK)->where('status', BodaCommissionPayment::PENDING)
                ->where('created_at', '>', now()->subSeconds(self::promptSeconds()))->orderByDesc('id')->first();
            if ($pending !== null) {
                return DispatchResult::refused(409, 'An M-Pesa prompt is already on its way to your phone.', 'payment_pending', ['payment' => $this->view($pending)]);
            }

            $owed = $this->owedCents((int) $rider->id);
            if ($owed <= 0) {
                return DispatchResult::refused(409, 'You have no fee to pay.', 'nothing_owed');
            }
            // M-Pesa takes whole shillings: a fee with cents may be rounded up, the rest goes to credit.
            if ($shillings * 100 > (int) (ceil($owed / 100) * 100)) {
                return DispatchResult::refused(409, 'That is more than you owe.', 'amount_above_owed', ['owed' => CommissionPolicy::kes($owed), 'currency' => config('boda.currency', 'KES')]);
            }
            if ($this->client((string) $rider->brand) === null) {
                return DispatchResult::refused(503, 'M-Pesa payments are not available right now. Try again later.', 'mpesa_unavailable');
            }

            return BodaCommissionPayment::create([
                'brand' => $rider->brand,
                'rider_id' => $rider->id,
                'amount_cents' => $shillings * 100,
                'phone' => $msisdn,
                'via' => BodaCommissionPayment::STK,
                'status' => BodaCommissionPayment::PENDING,
                'short_code' => $this->shortCode((string) $rider->brand),
                'callback_nonce' => bin2hex(random_bytes(32)),
                'idempotency_key' => $idempotencyKey,
            ]);
        });
        if ($result instanceof DispatchResult) {
            return $result;
        }

        $payment = $this->prompt($rider, $result, $shillings, $msisdn);
        if ($this->neverSent($payment)) {
            return DispatchResult::refused(503, 'M-Pesa could not send the prompt. Try again in a moment.', 'mpesa_unavailable', ['payment' => $this->view($payment)]);
        }

        return DispatchResult::ok(['payment' => $this->view($payment)], 202);
    }

    /**
     * The prompt itself, after the row is committed. A clear refusal fails the
     * row; no answer at all may still mean a prompt went out, so the row stays
     * pending and the callback (or the recovery query) decides.
     */
    private function prompt(BodaRider $rider, BodaCommissionPayment $payment, int $shillings, string $msisdn): BodaCommissionPayment
    {
        $client = $this->client((string) $payment->brand);
        $response = $client?->stkPush($msisdn, $shillings, self::promptAccount($payment), $this->callbackUrl($payment), 'Komiut fee');
        $reference = is_array($response) && (string) ($response['ResponseCode'] ?? '') === '0' ? ($response['CheckoutRequestID'] ?? null) : null;

        if (is_string($reference) && $reference !== '') {
            BodaCommissionPayment::whereKey($payment->id)->whereNull('rail_reference')->update(['rail_reference' => $reference]);
        } elseif ($client === null || $client->lastTokenFailure !== null || $this->refused($client->lastPushStatus, $response)) {
            // Never sent, or Daraja said no. A timeout, 408 or bare 5xx may still have put a prompt on the phone.
            BodaCommissionPayment::whereKey($payment->id)->where('status', BodaCommissionPayment::PENDING)
                ->whereNull('ledger_id')->whereNull('mpesa_receipt')
                ->update(['status' => BodaCommissionPayment::FAILED, 'failure' => 'other']);
        }
        $payment->refresh();
        $this->announce($payment);

        return $payment;
    }

    /**
     * Did Daraja answer that no prompt went out? A 2xx without ResponseCode 0, a
     * 4xx other than 408, or a 5xx carrying Daraja's own errorCode (it sends some
     * refusals that way). No answer, a 408 or a bare 5xx stay undecided.
     *
     * @param  array<string, mixed>|null  $response
     */
    private function refused(?int $status, ?array $response): bool
    {
        if ($status === null || $status === 408) {
            return false;
        }
        if ($status < 300) {
            return is_array($response);
        }
        if ($status < 500) {
            return true;
        }

        return is_array($response) && isset($response['errorCode']) && empty($response['CheckoutRequestID']);
    }

    private function neverSent(BodaCommissionPayment $payment): bool
    {
        return $payment->status === BodaCommissionPayment::FAILED && $payment->rail_reference === null && $payment->ledger_id === null;
    }

    private function callbackUrl(BodaCommissionPayment $payment): string
    {
        return url('/api/boda/commission/payments/'.$payment->callback_nonce.'/callback');
    }

    /**
     * Safaricom's verdict. Unauthenticated: a success is re-checked with stkQuery
     * before money moves, and the amount is the one we prompted for.
     *
     * @param  array<string, mixed>  $callback  Body.stkCallback
     */
    public function applyCallback(string $nonce, array $callback): ?BodaCommissionPayment
    {
        $payment = BodaCommissionPayment::where('callback_nonce', $nonce)->first();
        if ($payment === null) {
            return null;
        }
        if ($payment->isSettled()) {
            $this->lateReceipt($payment, $callback);

            return $payment->refresh();
        }

        // A send that timed out on our side: adopt the checkout only while we have none.
        $checkout = trim((string) ($callback['CheckoutRequestID'] ?? ''));
        if ($payment->rail_reference === null && $checkout !== '') {
            BodaCommissionPayment::whereKey($payment->id)->whereNull('rail_reference')->update(['rail_reference' => $checkout]);
            $payment->refresh();
        }
        if ($checkout !== '' && $checkout !== $payment->rail_reference) {
            Log::warning('boda commission callback: checkout does not match the payment', ['payment_id' => $payment->id]);

            return $payment;
        }

        $code = (string) ($callback['ResultCode'] ?? '');
        if ($code === '0') {
            $items = $this->items((array) ($callback['CallbackMetadata']['Item'] ?? []));
            $receipt = trim((string) ($items['MpesaReceiptNumber'] ?? ''));
            $paidAt = $this->time($items['TransactionDate'] ?? null);
            if ($receipt !== '') {
                // Kept before verifying: if stkQuery is down, recovery still has it.
                try {
                    BodaCommissionPayment::whereKey($payment->id)->whereNull('mpesa_receipt')->whereNull('ledger_id')
                        ->whereNotExists(fn ($q) => $q->from('boda_commission_payments as o')->where('o.mpesa_receipt', $receipt))
                        ->update(['mpesa_receipt' => $receipt, 'paid_at' => $paidAt]);
                } catch (UniqueConstraintViolationException) {
                    // Another payment took it in the same instant: closed below.
                }
                // That money is already another payment's: close this one so recovery can't credit it again.
                if ($payment->refresh()->mpesa_receipt === null
                    && BodaCommissionPayment::where('mpesa_receipt', $receipt)->whereKeyNot($payment->id)->exists()) {
                    Log::error('boda commission callback: receipt already credited to another payment, closed', ['payment_id' => $payment->id]);
                    if (BodaCommissionPayment::whereKey($payment->id)->whereNull('ledger_id')->whereNull('mpesa_receipt')
                        ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])
                        ->update(['status' => BodaCommissionPayment::FAILED, 'failure' => self::DUPLICATE]) > 0) {
                        $this->announce($payment->refresh());
                    }

                    return $payment->refresh();
                }
                if ($payment->mpesa_receipt !== null && $payment->mpesa_receipt !== $receipt) {
                    $this->keepOtherReceipt($payment, $receipt, $items, $callback);
                }
            }
            if ($this->verified($payment->refresh())) {
                $this->settle($payment, $receipt !== '' ? $receipt : null, $paidAt, 'stk_callback');
            } else {
                Log::warning('boda commission callback: success not verified, left for recovery', ['payment_id' => $payment->id]);
            }
            // Recovery may have settled it meanwhile, without a receipt.
            if ($payment->refresh()->isSettled()) {
                $this->lateReceipt($payment, $callback);
            }

            return $payment->refresh();
        }

        $this->fail($payment, $code);

        return $payment->refresh();
    }

    /**
     * Recovery settles on stkQuery, which carries no receipt: a success callback
     * arriving afterwards still fills it in, and takes the kept confirmation of
     * that transaction. A receipt other than the one held is kept for support.
     *
     * @param  array<string, mixed>  $callback
     */
    private function lateReceipt(BodaCommissionPayment $payment, array $callback): void
    {
        $checkout = trim((string) ($callback['CheckoutRequestID'] ?? ''));
        if ((string) ($callback['ResultCode'] ?? '') !== '0' || ($payment->rail_reference !== null && $checkout !== $payment->rail_reference)) {
            return;
        }
        $items = $this->items((array) ($callback['CallbackMetadata']['Item'] ?? []));
        $receipt = trim((string) ($items['MpesaReceiptNumber'] ?? ''));
        if ($receipt === '') {
            return;
        }
        if ($payment->mpesa_receipt !== null) {
            if ($payment->mpesa_receipt !== $receipt) {
                $this->keepOtherReceipt($payment, $receipt, $items, $callback);
            }

            return;
        }
        if ($payment->rail_reference === null) {
            return;
        }
        $updated = BodaCommissionPayment::whereKey($payment->id)->whereNull('mpesa_receipt')
            ->whereNotExists(fn ($q) => $q->from('boda_commission_payments as o')->where('o.mpesa_receipt', $receipt))
            ->update(['mpesa_receipt' => $receipt, 'paid_at' => $this->time($items['TransactionDate'] ?? null)]);
        if ($updated > 0) {
            $this->announce($payment->refresh());
            $row = DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper($receipt))->whereNull('payment_id')
                ->where('brand', (string) $payment->brand)->whereIn('reason', ['prompt_settled_unverified', self::UNROUTED])->first();
            if ($row !== null) {
                try {
                    $this->route($row, null);
                } catch (\Throwable $e) {
                    Log::error('boda paybill: linking a kept confirmation to its prompt failed', ['payment_id' => $payment->id, 'exception' => $e::class]);
                }
            }
        }
    }

    /**
     * A prompt's success callback naming a transaction other than the one its row
     * holds: real money the row can't take. Kept as second_payment, never credited
     * here. The prompt's amount, not the callback's: the body is unauthenticated.
     *
     * @param  array<string, mixed>  $items
     * @param  array<string, mixed>  $payload
     */
    private function keepOtherReceipt(BodaCommissionPayment $payment, string $receipt, array $items, array $payload): void
    {
        $transId = strtoupper(trim($receipt));
        if (preg_match('/^[A-Z0-9]{1,32}$/', $transId) !== 1 || $transId === strtoupper((string) $payment->mpesa_receipt)
            || BodaCommissionPayment::where('mpesa_receipt', $transId)->exists()) {
            return;
        }
        $row = [
            'brand' => (string) $payment->brand, 'reason' => 'second_payment', 'trans_id' => $transId, 'account' => self::promptAccount($payment),
            'amount_cents' => (int) $payment->amount_cents, 'msisdn' => mb_substr((string) ($items['PhoneNumber'] ?? ''), 0, 128) ?: null,
            'short_code' => $payment->short_code, 'paid_at' => $this->timeOrNull($items['TransactionDate'] ?? null),
            'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now(),
        ];
        if (DB::table('boda_paybill_confirmations')->insertOrIgnore($row) > 0) {
            Log::error('boda commission: a second M-Pesa transaction for one prompt, kept for support', ['payment_id' => $payment->id, 'trans_id' => $transId]);
            $this->alertKept((object) $row, 'second_payment');
        }
    }

    /** A refusal closes only a pending or timed-out payment holding no receipt. */
    private function fail(BodaCommissionPayment $payment, string $code): void
    {
        if ($code === '' || $code === '1037') {
            return;
        }
        $failure = self::FAILURES[$code] ?? 'other';
        $updated = BodaCommissionPayment::whereKey($payment->id)->whereNull('ledger_id')->whereNull('mpesa_receipt')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])
            ->update([
                'status' => $failure === 'cancelled' ? BodaCommissionPayment::CANCELLED : BodaCommissionPayment::FAILED,
                'failure' => $failure,
            ]);
        if ($updated > 0) {
            $this->announce($payment->refresh());
        }
    }

    /** Daraja's authenticated answer on this checkout. Fails closed. */
    private function verified(BodaCommissionPayment $payment): bool
    {
        if ($payment->rail_reference === null) {
            return false;
        }
        $answer = $this->client((string) $payment->brand)?->stkQuery((string) $payment->rail_reference);

        return is_array($answer) && (string) ($answer['ResultCode'] ?? '') === '0';
    }

    /**
     * Credit a verified payment once: ledger entry, completion and day settlement
     * commit together. Returns whether this call settled it.
     */
    public function settle(BodaCommissionPayment $payment, ?string $receipt, ?Carbon $paidAt, string $via): bool
    {
        $settled = DB::transaction(function () use ($payment, $receipt, $paidAt, $via): bool {
            $this->ledger->lockRider((int) $payment->rider_id);
            $fresh = BodaCommissionPayment::whereKey($payment->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->isSettled() || $fresh->failure === self::DUPLICATE) {
                return false;
            }
            if ($fresh->mpesa_receipt !== null && $receipt !== null && $receipt !== $fresh->mpesa_receipt) {
                // The receipt already held wins: one payment, one transaction. The other is kept for support.
                Log::error('boda commission: a second receipt for one payment, kept the first', ['payment_id' => $fresh->id]);
                $this->keepOtherReceipt($fresh, $receipt, ['TransactionDate' => $paidAt?->copy()->setTimezone('Africa/Nairobi')->format('YmdHis')], ['via' => $via]);
            }
            $receipt = $fresh->mpesa_receipt ?? $receipt;
            if ($receipt !== null && BodaCommissionPayment::where('mpesa_receipt', $receipt)->whereKeyNot($fresh->id)->exists()) {
                Log::error('boda commission: receipt already belongs to another payment', ['payment_id' => $fresh->id]);

                return false;
            }

            $reference = 'commission_payment:'.$fresh->id;
            $this->ledger->record((int) $fresh->rider_id, BodaRiderLedgerEntry::COMMISSION_PAYMENT, CommissionPolicy::kes((int) $fresh->amount_cents), $reference, note: $via);
            $ledgerId = (int) BodaRiderLedgerEntry::where('reference', $reference)->value('id');
            $fresh->forceFill([
                'status' => BodaCommissionPayment::COMPLETED,
                'failure' => null,
                'mpesa_receipt' => $receipt,
                'ledger_id' => $ledgerId,
                'paid_at' => $fresh->paid_at ?? $paidAt ?? now(),
                'completed_at' => now(),
            ])->save();
            $this->ledger->settle((int) $fresh->rider_id);

            return true;
        });
        if ($settled) {
            $this->announce($payment->refresh());
        }

        return $settled;
    }

    /**
     * Pending past the prompt's life: timed_out, which still means "may yet settle".
     * Rows nothing can resolve any more close as failed: a send no callback ever
     * claimed (no checkout to query), and timed-out prompts past the lookback.
     * A late success callback still settles either, whatever the status.
     */
    public function expire(): int
    {
        $stale = BodaCommissionPayment::where('via', BodaCommissionPayment::STK)->whereNull('ledger_id')->whereNull('mpesa_receipt')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->whereNull('rail_reference')->where('created_at', '<', now()->subMinutes(self::unclaimedMinutes())))
                ->orWhere('created_at', '<', now()->subHours(self::lookbackHours())))
            ->orderBy('id')->limit(500)->pluck('id');
        foreach ($stale as $id) {
            if (BodaCommissionPayment::whereKey($id)->whereNull('ledger_id')->whereNull('mpesa_receipt')
                ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])
                ->update(['status' => BodaCommissionPayment::FAILED, 'failure' => 'other']) > 0) {
                $this->announce(BodaCommissionPayment::findOrFail($id));
            }
        }

        $ids = BodaCommissionPayment::where('via', BodaCommissionPayment::STK)->where('status', BodaCommissionPayment::PENDING)->whereNull('ledger_id')
            ->where('created_at', '<', now()->subSeconds((int) config('boda.commission_payments.expire_seconds', 150)))
            ->orderBy('id')->limit(500)->pluck('id');
        $n = 0;
        foreach ($ids as $id) {
            if (BodaCommissionPayment::whereKey($id)->where('status', BodaCommissionPayment::PENDING)->whereNull('ledger_id')
                ->update(['status' => BodaCommissionPayment::TIMED_OUT]) > 0) {
                $n++;
                $this->announce(BodaCommissionPayment::findOrFail($id));
            }
        }

        return $n;
    }

    /**
     * Re-ask Daraja about unsettled prompts: timed-out ones (and pending ones past
     * the prompt's life), and failed or cancelled ones that hold a receipt. Each
     * row backs off on its own, so prompts nobody answers never crowd out newer
     * ones; a run stops asking after its time budget.
     *
     * @return array{recovered: int, closed: int, failures: int, deferred: int}
     */
    public function recover(): array
    {
        $out = ['recovered' => 0, 'closed' => 0, 'failures' => 0, 'deferred' => 0];
        $now = now();

        // Kept but never routed (the worker died, or routing threw): routed again, first, so a
        // prompt's own confirmation lands before receipt-less recovery settles that prompt.
        $stranded = DB::table('boda_paybill_confirmations')->whereNull('payment_id')->where('reason', self::UNROUTED)->where('brand', '<>', '')
            ->where('updated_at', '<', $now->copy()->subMinute())->orderBy('id')->limit(200)->get();
        foreach ($stranded as $row) {
            try {
                $out['recovered'] += (int) ($this->route($row, null) === 'settled');
            } catch (\Throwable $e) {
                $out['failures']++;
                Log::error('boda paybill: routing a kept confirmation failed again, continuing', ['trans_id' => $row->trans_id, 'exception' => $e::class]);
            }
        }
        $old = DB::table('boda_paybill_confirmations')->whereNull('payment_id')->where('reason', self::UNROUTED)
            ->where('created_at', '<', $now->copy()->subMinutes(self::UNROUTED_ALERT_MINUTES))->count();
        if ($old > 0) {
            $this->alert(new PlatformEvent(
                event: 'boda.paybill.unrouted',
                severity: 'critical',
                class: 'alert',
                title: 'Boda fee payments not routed',
                summary: "{$old} confirmed rider fee payment(s) could not be routed for over ".self::UNROUTED_ALERT_MINUTES.' minutes. Recovery keeps retrying; check the error log.',
                subject: ['type' => 'boda_paybill', 'id' => 'unrouted'],
                data: ['count' => $old],
                dedupeKey: 'boda.paybill.unrouted',
                windowMinutes: 60,
            ));
        }

        // Confirmed by Safaricom but not settled (settling failed): the confirmation is the proof, no query needed.
        $proven = DB::table('boda_paybill_confirmations as c')->join('boda_commission_payments as p', 'p.id', '=', 'c.payment_id')
            ->whereNull('p.ledger_id')->whereRaw("coalesce(p.failure, '') <> ?", [self::DUPLICATE])->where('c.updated_at', '<', $now->copy()->subMinute())
            ->orderBy('c.id')->limit(200)->get(['c.*']);
        foreach ($proven as $row) {
            try {
                $out['recovered'] += (int) ($this->route($row, null) === 'settled');
            } catch (\Throwable $e) {
                $out['failures']++;
                Log::error('boda paybill: settling failed again, continuing', ['trans_id' => $row->trans_id, 'exception' => $e::class, 'error' => $e->getMessage()]);
            }
        }

        $rows = BodaCommissionPayment::whereNull('ledger_id')->where('via', BodaCommissionPayment::STK)->whereNotNull('rail_reference')
            ->where('created_at', '>=', $now->copy()->subHours(self::lookbackHours()))
            ->where(fn (Builder $q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('status', BodaCommissionPayment::PENDING)
                    ->where('created_at', '<', $now->copy()->subSeconds((int) config('boda.commission_payments.expire_seconds', 150))))
                ->orWhere('status', BodaCommissionPayment::TIMED_OUT)
                ->orWhere(fn (Builder $q) => $q->whereNotNull('mpesa_receipt')->whereIn('status', [BodaCommissionPayment::FAILED, BodaCommissionPayment::CANCELLED])))
            ->orderByRaw('next_check_at asc nulls first')->orderByDesc('id')->limit(200)->get();

        $started = microtime(true);
        foreach ($rows as $payment) {
            if (microtime(true) - $started >= self::RECOVERY_BUDGET_SECONDS) {
                $out['deferred']++;

                continue;
            }
            $client = $this->client((string) $payment->brand);
            if ($client === null) {
                continue;
            }
            try {
                $answer = $client->stkQuery((string) $payment->rail_reference);
                $code = is_array($answer) ? (string) ($answer['ResultCode'] ?? '') : '';
                if ($code === '0') {
                    $out['recovered'] += (int) $this->settle($payment, null, null, 'stk_recovery');

                    continue;
                }
                if (in_array($code, self::FINAL_QUERY_CODES, true) && $payment->mpesa_receipt === null) {
                    $before = $payment->status;
                    $this->fail($payment, $code);
                    if ($payment->refresh()->status !== $before) {
                        $out['closed']++;

                        continue;
                    }
                }
                $this->backOff($payment);
            } catch (\Throwable $e) {
                $out['failures']++;
                $this->backOff($payment);
                Log::error('boda commission: recovery failed for one payment, continuing', ['payment_id' => $payment->id, 'exception' => $e::class, 'error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    /** Ask again in 1, 2, 4 ... minutes, at most hourly. */
    private function backOff(BodaCommissionPayment $payment): void
    {
        $checks = (int) $payment->checks + 1;
        BodaCommissionPayment::whereKey($payment->id)->whereNull('ledger_id')
            ->update(['checks' => min($checks, 1000), 'next_check_at' => now()->addMinutes(min(2 ** min($checks - 1, 6), 60))]);
    }

    /** The rider's own payment, or null. */
    public function find(BodaRider $rider, int $id): ?BodaCommissionPayment
    {
        return BodaCommissionPayment::where('rider_id', $rider->id)->whereKey($id)->first();
    }

    /**
     * The latest payment while it is still waiting, for me.payment: pending, or
     * timed out within the last few minutes. Older ones keep being checked but
     * no longer hold the home screen.
     */
    public function waiting(int $riderId): ?BodaCommissionPayment
    {
        $latest = BodaCommissionPayment::where('rider_id', $riderId)->orderByDesc('id')->first();
        if ($latest === null) {
            return null;
        }

        return $latest->status === BodaCommissionPayment::PENDING
            || ($latest->status === BodaCommissionPayment::TIMED_OUT && $latest->created_at?->gt(now()->subMinutes(self::unclaimedMinutes())))
            ? $latest : null;
    }

    /** Everything owed, today included, net of credit. */
    private function owedCents(int $riderId): int
    {
        return CommissionPolicy::cents($this->ledger->owed($riderId)['total']);
    }

    /** @return array<string, mixed> */
    public function view(BodaCommissionPayment $p): array
    {
        // The days this payment still pays: a later correction may have undone some.
        $days = [];
        $range = $p->ledger_id === null ? null : DB::table('boda_rider_allocations')->where('ledger_id', $p->ledger_id)
            ->selectRaw('min(day) as first_day, max(day) as last_day')->first();
        if ($range?->first_day !== null) {
            $standing = $this->ledger->standing((int) $p->rider_id, substr((string) $range->first_day, 0, 10), substr((string) $range->last_day, 0, 10));
            foreach ($standing as $day => $byLedger) {
                if (($byLedger[(int) $p->ledger_id] ?? 0) > 0) {
                    $days[] = ['date' => $day, 'amount' => CommissionPolicy::kes($byLedger[(int) $p->ledger_id])];
                }
            }
        }

        return [
            'id' => (int) $p->id,
            'amount' => CommissionPolicy::kes((int) $p->amount_cents),
            'currency' => config('boda.currency', 'KES'),
            'phone' => $p->phone,
            'via' => $p->via,
            'status' => $p->status,
            'failure' => in_array($p->status, [BodaCommissionPayment::FAILED, BodaCommissionPayment::CANCELLED], true) ? (in_array($p->failure, [null, self::DUPLICATE], true) ? 'other' : $p->failure) : null,
            'mpesa_receipt' => $p->status === BodaCommissionPayment::COMPLETED ? $p->mpesa_receipt : null,
            'vat' => CommissionPolicy::kes(CommissionPolicy::vat((int) $p->amount_cents)),
            'etims_invoice_number' => null,
            'days' => array_values($days),
            'created_at' => $p->created_at?->copy()->utc()->toIso8601String(),
            'completed_at' => $p->completed_at?->copy()->utc()->toIso8601String(),
        ];
    }

    /** Minutes a send may go unclaimed by any callback, and a timed-out prompt stays on screen. */
    public static function unclaimedMinutes(): int
    {
        return max(5, (int) config('boda.commission_payments.unclaimed_minutes', 15));
    }

    private static function lookbackHours(): int
    {
        return (int) config('boda.commission_payments.lookback_hours', 48);
    }

    public static function promptSeconds(): int
    {
        return (int) config('boda.commission_payments.prompt_seconds', 120);
    }

    private function announce(BodaCommissionPayment $payment): void
    {
        try {
            $userId = (int) BodaRider::whereKey($payment->rider_id)->value('user_id');
            BodaCommissionPaymentChanged::dispatch($userId, $this->view($payment));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<string, mixed>
     */
    private function items(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $item = (array) $item;
            if (is_string($item['Name'] ?? null)) {
                $out[$item['Name']] = $item['Value'] ?? null;
            }
        }

        return $out;
    }

    private function timeOrNull(mixed $raw): ?Carbon
    {
        $raw = trim((string) $raw);
        if (preg_match('/^\d{14}$/', $raw) !== 1) {
            return null;
        }
        try {
            return Carbon::createFromFormat('YmdHis', $raw, 'Africa/Nairobi')?->utc() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function time(mixed $raw): Carbon
    {
        try {
            // Daraja sends Nairobi wall-clock YmdHis.
            return Carbon::createFromFormat('YmdHis', trim((string) $raw), 'Africa/Nairobi')?->utc() ?: now();
        } catch (\Throwable) {
            return now();
        }
    }
}
