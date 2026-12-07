<?php

declare(strict_types=1);

namespace App\Services\Boda;

use App\Events\Boda\BodaCommissionPaymentChanged;
use App\Models\Boda\BodaCommissionPayment;
use App\Models\Boda\BodaRider;
use App\Models\Boda\BodaRiderLedgerEntry;
use App\Models\User;
use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\PullTransactionImporter;
use App\Services\Platform\AuditLogger;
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

    /** A kept confirmation support decided is not a fee payment: no longer re-alerted. */
    public const DISMISSED = 'dismissed';

    /** Minutes a confirmation may stay unrouted before support is alerted. */
    private const UNROUTED_ALERT_MINUTES = 5;

    /** A send whose push answer was lost and no callback can name: support checks for KP<id>. */
    private const UNCONFIRMED = 'unconfirmed';

    /** Past the lookback holding a callback receipt Daraja never confirmed: still asked about, support alerted. */
    private const UNVERIFIED_RECEIPT = 'unverified_receipt';

    /** Prompts past the lookback asked per recovery run: one never asked (e.g. after an outage) once, one holding a receipt. */
    private const PAST_LOOKBACK_ASKS = 20;

    /** Past the lookback without a final stkQuery answer: left open, no longer asked. */
    private const UNANSWERED = 'unanswered';

    /** Support found no KP<id> transaction on the statement (boda:settle-payment --unpaid). A later KP<id> C2B still settles it. */
    private const STATEMENT_UNPAID = 'statement_unpaid';

    /** What the app may show as failure; anything internal reads as other. */
    private const PUBLIC_FAILURES = ['cancelled', 'not_enough_money', 'wrong_pin', 'phone_busy', 'other'];

    /** @var list<int> */
    private array $blocking = [];

    /** @var list<int> */
    private array $refused = [];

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
     * A client on the shortcode the prompt went out on: the current one, or an
     * earlier one still listed with its passkey. Null when that shortcode has none.
     */
    public function clientFor(BodaCommissionPayment $payment): ?DarajaClient
    {
        $brand = (string) $payment->brand;
        $code = ltrim(trim((string) $payment->short_code), '0');
        $current = $code === '' || $code === ltrim((string) $this->shortCode($brand), '0');
        if ($current && ($client = $this->client($brand)) !== null) {
            return $client;
        }
        // An earlier code (or the current one with its passkey blanked to stop prompts) stays verifiable when listed.
        $passKey = $this->previousShortCodes($brand)[$code] ?? null;
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        if (trim((string) ($c['consumer_key'] ?? '')) === '' || trim((string) ($c['consumer_secret'] ?? '')) === '') {
            return null;
        }

        return $passKey === null ? null : new DarajaClient(
            (string) $c['consumer_key'], (string) $c['consumer_secret'], trim((string) ($payment->short_code ?: $this->shortCode($brand))), $passKey,
            (bool) config('boda.commission_payments.live', true),
        );
    }

    /**
     * Earlier prompt shortcodes => passkey, without leading zeros. Config is a
     * map or "code:passkey,code:passkey".
     *
     * @return array<string, string>
     */
    private function previousShortCodes(string $brand): array
    {
        $raw = config("boda.commission_payments.brands.{$brand}.previous_short_codes");
        $pairs = is_array($raw) ? $raw : [];
        if (! is_array($raw)) {
            foreach (explode(',', (string) $raw) as $pair) {
                [$code, $key] = array_pad(explode(':', $pair, 2), 2, '');
                $pairs[$code] = $key;
            }
        }
        $out = [];
        foreach ($pairs as $code => $key) {
            $code = ltrim(trim((string) $code), '0');
            if ($code !== '' && trim((string) $key) !== '') {
                $out[$code] = trim((string) $key);
            }
        }

        return $out;
    }

    /**
     * Whether the fee is collected in the app for this brand: the switch is on and
     * riders have a way to pay (a complete prompt setup whose shortcode Pull covers,
     * or Paybill). Off, the app shows no fee screens and nobody is blocked for owing.
     */
    public static function gateOn(string $brand): bool
    {
        if (! config('boda.commission_cap_enabled', false)) {
            return false;
        }
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        $set = fn (string $k): bool => trim((string) ($c[$k] ?? '')) !== '';
        $stk = $set('short_code') && $set('consumer_key') && $set('consumer_secret') && $set('pass_key')
            && self::pullRegistered($brand, (string) $c['short_code']);

        return $stk || self::paybillShown($brand);
    }

    /**
     * Whether riders are shown the Paybill: its URL is registered and Pull, with
     * the app's keys, covers its shortcode, so a confirmation lost is still found.
     */
    public static function paybillShown(string $brand): bool
    {
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        $code = trim((string) ($c['paybill_short_code'] ?? '')) ?: trim((string) ($c['short_code'] ?? ''));

        return trim((string) ($c['consumer_key'] ?? '')) !== '' && trim((string) ($c['consumer_secret'] ?? '')) !== ''
            && self::paybillRegistered($brand) && self::pullRegistered($brand, $code);
    }

    /**
     * Whether Daraja Pull is registered for this brand shortcode. A prompt needs it:
     * a paid prompt whose push answer or callback was lost is proven only by Pull
     * (an STK payment is never C2B-confirmed).
     */
    public static function pullRegistered(string $brand, ?string $shortCode): bool
    {
        $code = ltrim(trim((string) $shortCode), '0');

        return $code !== '' && DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereNotNull('registered_at')->get()
            ->contains(fn (object $r): bool => ltrim(trim((string) $r->short_code), '0') === $code && self::pullCovered($r, $brand));
    }

    /** A Pull state row registered under the brand's current Daraja app (its consumer key's hash). */
    public static function pullCovered(?object $row, string $brand): bool
    {
        $hash = self::appKeyHash($brand);

        return $row?->registered_at !== null && $hash !== null && is_string($row->app_key_hash ?? null) && hash_equals($row->app_key_hash, $hash);
    }

    /** sha256 of the brand's consumer key (never the key), or null without one. */
    public static function appKeyHash(string $brand): ?string
    {
        $key = trim((string) config("boda.commission_payments.brands.{$brand}.consumer_key"));

        return $key === '' ? null : hash('sha256', $key);
    }

    /**
     * Called once Daraja answers 1000/1001 to registering the shortcode for Pull.
     * Pull never covers what came before a registration: payments taken on it
     * before the first one open a gap (alerted daily until boda:close-pull-gap).
     * A registration that was lost (blind) or made under other keys is a new one:
     * coverage restarts now, and the window since the last full pull is a gap.
     */
    public static function recordPullRegistration(string $brand, string $shortCode): void
    {
        // One commit: a registration stored without its gap would read as covered, and the gap be lost.
        DB::transaction(fn () => self::registerPull($brand, $shortCode));
    }

    private static function registerPull(string $brand, string $shortCode): void
    {
        $code = ltrim(trim($shortCode), '0');
        $before = DB::table('boda_pull_shortcodes')->where('brand', $brand)->lockForUpdate()->get()->first(fn (object $r): bool => ltrim(trim((string) $r->short_code), '0') === $code);
        $lost = $before?->registered_at !== null && ($before->blind_at !== null || ! self::pullCovered($before, $brand));
        DB::table('boda_pull_shortcodes')->upsert([[
            'brand' => $brand, 'short_code' => $before->short_code ?? trim($shortCode), 'registered_at' => $lost ? now() : ($before?->registered_at ?? now()),
            'pulled_to' => $lost ? now() : $before?->pulled_to,
            'app_key_hash' => self::appKeyHash($brand), 'blind_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]], ['brand', 'short_code'], ['registered_at', ...($lost ? ['pulled_to'] : []), 'app_key_hash', 'blind_at', 'updated_at']);
        $since = match (true) {
            $before?->registered_at === null => self::takenSince($brand, $code),
            $lost => Carbon::parse((string) ($before->pulled_to ?? $before->registered_at), 'UTC'),
            default => null,
        };
        if ($since !== null && $since->lt(now())) {
            $row = DB::table('boda_pull_shortcodes')->where('brand', $brand)->where('short_code', $before->short_code ?? trim($shortCode))->first();
            DB::table('boda_pull_shortcodes')->where('id', $row->id)->update([
                'gap_from' => $row->gap_from !== null ? Carbon::parse((string) $row->gap_from, 'UTC')->min($since) : $since,
                'gap_to' => $row->gap_to !== null ? Carbon::parse((string) $row->gap_to, 'UTC')->max(now()) : now(), 'updated_at' => now(),
            ]);
            Log::error('boda paybill pull: payments taken while the shortcode was not registered for Pull', ['brand' => $brand, 'short_code' => $code]);
        }
    }

    /** The earliest payment we know the brand took on this shortcode (kept confirmation or prompt), or null. */
    public static function takenSince(string $brand, string $shortCode): ?Carbon
    {
        $code = ltrim(trim($shortCode), '0');
        $on = fn ($q) => $q->where('brand', $brand)->whereRaw("ltrim(coalesce(short_code, ''), '0') = ?", [$code]);
        $times = array_filter([
            $on(DB::table('boda_paybill_confirmations'))->min(DB::raw('coalesce(paid_at, created_at)')),
            $on(DB::table('boda_commission_payments'))->min('created_at'),
        ], fn ($t): bool => $t !== null);

        return $times === [] ? null : min(array_map(fn ($t): Carbon => Carbon::parse((string) $t, 'UTC'), $times));
    }

    /**
     * Whether Safaricom accepted the brand's current confirmation URL on its
     * current Paybill (boda:register-paybill). Until then no rider is shown it.
     */
    public static function paybillRegistered(string $brand): bool
    {
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        $code = ltrim(trim((string) ($c['paybill_short_code'] ?? '')) ?: trim((string) ($c['short_code'] ?? '')), '0');
        if ($code === '' || self::usableSecret($c['c2b_secret'] ?? null) === null) {
            return false;
        }
        $row = DB::table('boda_paybill_registrations')->where('brand', $brand)->first(['short_code', 'url_hash']);
        if ($row === null || ltrim((string) $row->short_code, '0') !== $code) {
            return false;
        }
        foreach (self::acceptedSecrets($brand) as $secret) {
            if (hash_equals((string) $row->url_hash, hash('sha256', self::confirmationUrlFor($secret)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The brand's current C2B secret, then earlier ones Safaricom may still post to.
     *
     * @return list<string>
     */
    private static function acceptedSecrets(string $brand): array
    {
        $current = self::usableSecret(config("boda.commission_payments.brands.{$brand}.c2b_secret"));
        if ($current === null) {
            return [];
        }
        $previous = config("boda.commission_payments.brands.{$brand}.previous_c2b_secrets");
        $out = [$current];
        foreach (is_array($previous) ? $previous : explode(',', (string) $previous) as $s) {
            if (($s = self::usableSecret($s)) !== null && ! in_array($s, $out, true)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /** Called once Safaricom answers ResponseCode 0 to registering the brand's current URL ($url: one it delivered on). */
    public function recordRegistration(string $brand, string $shortCode, ?string $url = null): void
    {
        $url ??= $this->c2bConfirmationUrl($brand);
        if ($url === null) {
            return;
        }
        DB::table('boda_paybill_registrations')->upsert([[
            'brand' => $brand, 'short_code' => trim($shortCode), 'url_hash' => hash('sha256', $url),
            'registered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]], ['brand'], ['short_code', 'url_hash', 'registered_at', 'updated_at']);
    }

    /**
     * A confirmation Safaricom delivered for the brand's Paybill proves the URL it
     * arrived on is registered, e.g. one whose answer was lost and is now refused as
     * "already registered". Only that URL is recorded, and only if it is one of the
     * brand's under the current callback root. $deliveredTo is the request's host
     * and path. Only the live URL calls this, never Pull or a replay.
     *
     * @param  array<string, mixed>  $fields
     */
    public function noteDelivered(string $brand, array $fields, #[\SensitiveParameter] string $deliveredTo): void
    {
        $code = $this->paybillShortCode($brand);
        if ($code === null || ! is_scalar($fields['BusinessShortCode'] ?? null) || ltrim(trim((string) $fields['BusinessShortCode']), '0') !== ltrim($code, '0')
            || self::paybillRegistered($brand)) {
            return;
        }
        foreach (self::acceptedSecrets($brand) as $secret) {
            $url = self::confirmationUrlFor($secret);
            if (hash_equals(self::hostAndPath($url), self::hostAndPath($deliveredTo))) {
                $this->recordRegistration($brand, $code, $url);

                return;
            }
        }
    }

    /** "host/path", lower-cased host, no scheme or port: TLS ends at the load balancer. */
    public static function hostAndPath(#[\SensitiveParameter] string $url): string
    {
        $url = str_contains($url, '://') ? $url : 'https://'.ltrim($url, '/');

        return strtolower((string) parse_url($url, PHP_URL_HOST)).'/'.trim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    /** A client on the brand's Paybill for C2B registration and Pull: those need only the app's consumer keys. */
    public function c2bClient(string $brand): ?DarajaClient
    {
        $c = (array) config("boda.commission_payments.brands.{$brand}", []);
        $code = $this->paybillShortCode($brand);
        if ($code === null || trim((string) ($c['consumer_key'] ?? '')) === '' || trim((string) ($c['consumer_secret'] ?? '')) === '') {
            return null;
        }

        return new DarajaClient((string) $c['consumer_key'], (string) $c['consumer_secret'], $code, (string) ($c['pass_key'] ?? ''),
            (bool) config('boda.commission_payments.live', true));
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
    private static function usableSecret(#[\SensitiveParameter] mixed $secret): ?string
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
     * the Paybill, the prompt's own, and earlier ones still registered to its URL.
     *
     * @return list<string>
     */
    public function paybillShortCodes(string $brand): array
    {
        $previous = config("boda.commission_payments.brands.{$brand}.previous_paybill_short_codes");
        $codes = [$this->paybillShortCode($brand), $this->shortCode($brand), ...array_map('strval', array_keys($this->previousShortCodes($brand))),
            ...(is_array($previous) ? $previous : explode(',', (string) $previous))];

        return array_values(array_unique(array_filter(array_map(fn ($c): string => ltrim(trim((string) $c), '0'), $codes), fn (string $c): bool => $c !== '')));
    }

    /**
     * Shortcodes Daraja Pull covers for this brand: the current Paybill and prompt
     * codes as configured, then earlier ones still listed (a lost payment there is
     * still credited, so it must still be found).
     *
     * @return list<string>
     */
    public function pullShortCodes(string $brand): array
    {
        $previous = config("boda.commission_payments.brands.{$brand}.previous_paybill_short_codes");
        $codes = [];
        foreach ([$this->paybillShortCode($brand), $this->shortCode($brand), ...array_map('strval', array_keys($this->previousShortCodes($brand))),
            ...(is_array($previous) ? $previous : explode(',', (string) $previous))] as $code) {
            $code = trim((string) $code);
            if (ltrim($code, '0') !== '') {
                $codes[ltrim($code, '0')] ??= $code;
            }
        }

        return array_values($codes);
    }

    /**
     * Whether any brand credits confirmations for this shortcode, or had it (Pull
     * still knows it): an unknown URL's body is kept only then.
     */
    public function anyBrandShortCode(mixed $code): bool
    {
        $code = is_scalar($code) ? ltrim(trim((string) $code), '0') : '';
        if ($code === '') {
            return false;
        }
        foreach (array_keys((array) config('boda.commission_payments.brands', [])) as $brand) {
            if (in_array($code, $this->paybillShortCodes((string) $brand), true)) {
                return true;
            }
        }

        return DB::table('boda_pull_shortcodes')->whereRaw("ltrim(short_code, '0') = ?", [$code])->exists();
    }

    private function c2bSecret(string $brand): ?string
    {
        return self::usableSecret(config("boda.commission_payments.brands.{$brand}.c2b_secret"));
    }

    /** me.commission.paybill: null until the brand's confirmation URL and Pull are registered. */
    public function paybill(BodaRider $rider): ?array
    {
        $code = $this->paybillShortCode((string) $rider->brand);

        return $code !== null && self::paybillShown((string) $rider->brand)
            ? ['business_number' => $code, 'account' => self::account($rider)]
            : null;
    }

    /** Which brand's C2B confirmation URL this secret (current or earlier) belongs to, or null. */
    public function brandForC2bSecret(#[\SensitiveParameter] string $candidate): ?string
    {
        $match = null;
        foreach (array_keys((array) config('boda.commission_payments.brands', [])) as $brand) {
            foreach (self::acceptedSecrets((string) $brand) as $secret) {
                if (hash_equals($secret, $candidate)) {
                    $match = (string) $brand;
                }
            }
        }

        return $match;
    }

    public function c2bConfirmationUrl(string $brand): ?string
    {
        $secret = $this->c2bSecret($brand);

        return $secret === null ? null : self::confirmationUrlFor($secret);
    }

    private static function confirmationUrlFor(#[\SensitiveParameter] string $secret): string
    {
        return self::callbackRoot().'/api/boda/commission/c2b/'.$secret.'/confirmation';
    }

    public function c2bValidationUrl(string $brand): ?string
    {
        $secret = $this->c2bSecret($brand);

        return $secret === null ? null : self::callbackRoot().'/api/boda/commission/c2b/'.$secret.'/validation';
    }

    /** Where Safaricom posts back: configured, never the current request's (forgeable) host. */
    private static function callbackRoot(): string
    {
        return rtrim((string) (config('boda.commission_payments.callback_root') ?: config('app.url')), '/');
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
            'paid_at' => $paidAt = $this->timeOrNull($fields['TransTime'] ?? null), 'payload' => json_encode($fields),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($paidAt !== null) {
            // A copy kept without a time (Pull's clock unknown): Safaricom's later copy supplies it, and to its payment.
            DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->where('brand', $brand)->whereNull('paid_at')
                ->update(['paid_at' => $paidAt, 'updated_at' => now()]);
            DB::table('boda_commission_payments')->where('mpesa_receipt', $transId)->where('brand', $brand)->whereNull('paid_at')->update(['paid_at' => $paidAt]);
        }
        if ($reason !== null && $reason !== self::UNROUTED) {
            // The account is often a phone number or ID: support reads it from the table.
            Log::warning('boda paybill: payment kept for support', ['brand' => $brand, 'trans_id' => $transId, 'reason' => $reason]);
        }

        return DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->first();
    }

    /**
     * Support attaching a kept payment to the rider who made it. A KP<id> payment
     * that could be that prompt's own (same amount and shortcode) lands on the
     * prompt whatever its time, or becomes the receipt of one settled without one;
     * it is never booked apart while the prompt's own transaction is unknown.
     * $asNew books it as the rider's own Paybill payment (a second payment: the
     * prompt is settled on another receipt); $anyShortCode takes a payment to an
     * unlisted shortcode that came on this brand's own secret URL. A row that came
     * on no brand's URL, and $anyShortCode, need $statementChecked: neither the URL
     * nor its shortcode proves the money reached us. A credit made here is marked
     * manual (listed in the daily reconciliation, reversible).
     */
    public function matchPaybill(string $transId, BodaRider $rider, bool $asNew = false, bool $anyShortCode = false, bool $statementChecked = false, bool $booked = false): BodaCommissionPayment|string
    {
        $row = DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper(trim($transId)))->first();
        if ($row === null) {
            return 'not_found';
        }
        if (! $statementChecked && ((string) $row->brand === '' || $anyShortCode) && $row->payment_id === null) {
            return 'statement_unchecked';
        }
        $brand = (string) $rider->brand;
        $code = ltrim(trim((string) $row->short_code), '0');
        $listed = in_array($code, $this->paybillShortCodes($brand), true);
        // A code dropped from config that Pull still knows for this brand was its own too (a stale registration's posts).
        $known = $listed || ($code !== '' && DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereRaw("ltrim(short_code, '0') = ?", [$code])->exists());
        $codeOk = $known || ($anyShortCode && (string) $row->brand === $brand);
        // Kept on no brand's URL ('') for a code this brand has (or had): support's say-so brands it below.
        if (((string) $row->brand !== '' && (string) $row->brand !== $brand) || ! $codeOk || (int) $row->amount_cents <= 0) {
            return 'other_brand';
        }
        if ($row->payment_id !== null && BodaCommissionPayment::whereKey($row->payment_id)->whereNotNull('ledger_id')->exists()) {
            return 'already_matched';
        }
        if ($this->kpRefused($row, $brand, $rider, $asNew)) {
            return 'prompt_receipt_unknown';
        }
        if ((string) $row->brand !== $brand) {
            DB::table('boda_paybill_confirmations')->where('id', $row->id)->where('brand', (string) $row->brand)->whereNull('payment_id')
                ->update(['brand' => $brand, 'updated_at' => now()]);
            $row = DB::table('boda_paybill_confirmations')->where('id', $row->id)->first();
            if ((string) $row->brand !== $brand) {
                return 'other_brand';
            }
        }

        $manual = $booked ? 'book' : 'match'.($asNew ? ' --as-new' : '').($anyShortCode ? ' --any-shortcode' : '').($statementChecked ? ' --statement-checked' : '');
        $outcome = $this->route($row, $rider, $asNew, $manual);
        $paymentId = DB::table('boda_paybill_confirmations')->where('id', $row->id)->value('payment_id');
        if ($paymentId === null) {
            return $outcome;
        }
        $payment = BodaCommissionPayment::findOrFail($paymentId);
        if (! $payment->isSettled() && $payment->failure === self::DUPLICATE) {
            // Credited by support's adjustment (settle-payment --adjusted): nothing more.
            return 'adjusted';
        }

        return (int) $payment->rider_id === (int) $rider->id ? $payment : 'other_rider';
    }

    /**
     * Support: record a hand payment (BR<rider id>, or --rider) found on the
     * statement that Safaricom can no longer deliver, then credit it as
     * match-paybill does. Only then can a TransID typed wrong never be followed
     * by Safaricom's real copy crediting again: paid over Pull's 48h ago, and no
     * trace of it anywhere (kept row, boda mpesa_logs, refused callback, a receipt).
     * A KP<id> (prompt) payment is never booked: its prompt settles on stkQuery,
     * Pull, a kept body or a kept row (match-paybill), or closes --unpaid.
     */
    public function bookPaybill(string $brand, string $transId, float $amount, string $shortCode, string $account, Carbon $paidAt, ?BodaRider $rider): BodaCommissionPayment|string
    {
        $transId = strtoupper(trim($transId));
        if (preg_match('/^[A-Z0-9]{1,32}$/', $transId) !== 1 || CommissionPolicy::cents($amount) <= 0) {
            return 'invalid';
        }
        if (self::paymentIdFromAccount($account) !== null) {
            return 'prompt_account';
        }
        // A code dropped from config the brand once had (its Pull row records it) is the brand's too.
        $code = ltrim(trim($shortCode), '0');
        $listed = in_array($code, $this->paybillShortCodes($brand), true);
        if (! $listed && ! DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereRaw("ltrim(short_code, '0') = ?", [$code])->exists()) {
            return 'other_shortcode';
        }
        if ($paidAt->gt(now())) {
            return 'future_time';
        }
        if (self::bookableFrom($paidAt)->gt(now())) {
            return 'within_pull';
        }
        if (DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->exists()) {
            return 'already_kept';
        }
        // Safaricom's copy reached us (C2B body, Pull row) but was never kept.
        $logged = DB::table('mpesa_logs')->where('trans_id', $transId)
            ->where(fn ($q) => $q->where('ip_address', 'like', 'boda-c2b:%')->orWhere('ip_address', 'like', 'boda-pull:%'))->pluck('ip_address')->all();
        if ($logged !== []) {
            return array_filter($logged, fn ($ip): bool => str_starts_with((string) $ip, 'boda-c2b:')) !== [] ? 'in_log' : 'in_pull_log';
        }
        if (($this->refused = $this->refusedCallbacks($transId)) !== []) {
            return 'refused_callback';
        }
        if (BodaCommissionPayment::where('mpesa_receipt', $transId)->exists()) {
            return 'already_paid';
        }
        if ($rider === null) {
            $riderId = self::riderIdFromAccount($account);
            $rider = $riderId === null ? null : BodaRider::whereKey($riderId)->where('brand', $brand)->first();
        }
        if ($rider === null || (string) $rider->brand !== $brand) {
            return 'no_rider';
        }
        $row = $this->keep($brand, [
            'TransactionType' => 'Pay Bill', 'TransID' => $transId, 'TransTime' => $paidAt->copy()->setTimezone('Africa/Nairobi')->format('YmdHis'),
            'TransAmount' => number_format($amount, 2, '.', ''), 'BusinessShortCode' => trim($shortCode), 'BillRefNumber' => trim($account),
            'Source' => 'support', 'BookedAt' => now()->toIso8601String(),
        ], 'manual');
        if ($row === null) {
            return 'invalid';
        }

        return $this->matchPaybill($transId, $rider, false, ! $listed, statementChecked: true, booked: true);
    }

    /** The earliest a payment made at $paidAt may be booked: past Pull's 48h and its clock slack. */
    public static function bookableFrom(Carbon $paidAt): Carbon
    {
        return $paidAt->copy()->utc()->addHours(PaybillPull::MAX_HOURS)->addSeconds(PullTransactionImporter::MAX_CLOCK_DRIFT);
    }

    /**
     * Not-yet-replayed refused_callbacks rows a replay would deliver as Safaricom's
     * copy of $transId: a C2B confirmation on a secret we issued, for one of our
     * shortcodes, or a prompt callback on a real payment's nonce and checkout.
     * Anything else (a guessed URL, a validation post, junk) proves nothing. Ids only.
     *
     * @return list<int>
     */
    private function refusedCallbacks(string $transId): array
    {
        $out = [];
        $rows = DB::table('refused_callbacks')->where('path', 'like', '%/boda/commission/%')->whereNull('replayed_at')
            ->where('body', 'ilike', '%'.$transId.'%')->orderBy('id')->limit(50)->get(['id', 'path', 'body']);
        foreach ($rows as $r) {
            $body = json_decode((string) $r->body, true);
            if (! is_array($body)) {
                continue;
            }
            if (preg_match('#(?:^|/)boda/commission/c2b/([A-Za-z0-9_-]{32,128})/confirmation$#', (string) $r->path, $m) === 1) {
                $brand = $this->brandForC2bSecret($m[1]);
                $code = is_scalar($body['BusinessShortCode'] ?? null) ? ltrim(trim((string) $body['BusinessShortCode']), '0') : '';
                $ok = $brand !== null && is_scalar($body['TransID'] ?? null) && strtoupper(trim((string) $body['TransID'])) === $transId
                    && is_numeric($body['TransAmount'] ?? null) && CommissionPolicy::cents((float) $body['TransAmount']) > 0 && $code !== ''
                    && (in_array($code, $this->paybillShortCodes($brand), true)
                        || DB::table('boda_pull_shortcodes')->where('brand', $brand)->whereRaw("ltrim(short_code, '0') = ?", [$code])->exists());
            } elseif (preg_match('#(?:^|/)boda/commission/payments/([a-f0-9]{64})/callback$#', (string) $r->path, $m) === 1) {
                $p = BodaCommissionPayment::where('callback_nonce', $m[1])->first();
                $cb = (array) ($body['Body']['stkCallback'] ?? []);
                $receipt = strtoupper(trim((string) ($this->items((array) ($cb['CallbackMetadata']['Item'] ?? []))['MpesaReceiptNumber'] ?? '')));
                $ok = $p !== null && $p->rail_reference !== null && $this->ownCheckout($p, $cb) && (string) ($cb['ResultCode'] ?? '') === '0'
                    && $receipt === $transId && $p->mpesa_receipt !== $transId;
            } else {
                $ok = false;
            }
            if ($ok) {
                $out[] = (int) $r->id;
            }
        }

        return $out;
    }

    /** @return list<int> refused_callbacks ids that stopped the last booking (refused_callback) */
    public function refusedCallbackIds(): array
    {
        return $this->refused;
    }

    /**
     * Route a kept confirmation to the one payment row it belongs to and settle it.
     * Re-entrant: a link already made is followed, never made again. $forRider is
     * support naming the rider (match-paybill); null is Safaricom's delivery.
     * $manual marks a credit support made (match-paybill, book-paybill).
     */
    private function route(object $row, ?BodaRider $forRider, bool $asNew = false, ?string $manual = null): string
    {
        if ($row->payment_id === null && $forRider === null && $row->reason === self::DISMISSED) {
            // Support decided it: a later copy never undoes that; match-paybill still can.
            return 'unmatched';
        }
        if ($row->payment_id === null) {
            $linked = $this->link($row, $forRider, $asNew, $forRider !== null ? $manual : null);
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
            $payment->via === BodaCommissionPayment::STK ? 'stk_c2b' : 'paybill', $forRider !== null ? $manual : null) ? 'settled' : 'duplicate';
    }

    /**
     * Links the confirmation to its payment row (made here if need be), or says why
     * not. Safaricom's delivery lands a KP<id> payment on its prompt inside the
     * prompt's window or when it is the prompt's receipt; support (forRider) on any
     * payment that could be its own. $manual is written with the link, so a credit
     * recovery finishes after a failed settle is still support's.
     */
    private function link(object $row, ?BodaRider $forRider, bool $asNew = false, ?string $manual = null): ?string
    {
        $asNew = $asNew && $forRider !== null;
        $own = $asNew ? null : $this->ownPrompt($row, (string) $row->brand);
        // Outside the window: support's say-so, or the prompt already holds this very receipt.
        $prompt = $asNew ? null : ($this->promptFor($row)
            ?? ($own !== null && ($forRider !== null || $own->mpesa_receipt === (string) $row->trans_id) ? $own : null));
        $promptId = self::paymentIdFromAccount((string) $row->account);
        $riderId = $prompt !== null ? (int) $prompt->rider_id : ($forRider?->id ?? self::riderIdFromAccount((string) $row->account));
        $rider = $riderId === null ? null : BodaRider::whereKey($riderId)->where('brand', (string) $row->brand)->first();
        if ($rider === null) {
            $this->markKept($row, $promptId !== null ? 'prompt_mismatch' : 'no_rider');

            return 'unmatched';
        }
        if ($forRider !== null && (int) $forRider->id !== (int) $rider->id) {
            return 'other_rider';
        }

        return DB::transaction(function () use ($row, $rider, $prompt, $forRider, $manual): ?string {
            $this->ledger->lockRider((int) $rider->id);
            $fresh = DB::table('boda_paybill_confirmations')->where('id', $row->id)->lockForUpdate()->first();
            if ($fresh->payment_id !== null) {
                return null;
            }
            $transId = (string) $fresh->trans_id;
            if ($prompt !== null) {
                $p = BodaCommissionPayment::whereKey($prompt->id)->lockForUpdate()->first();
                if ($p->failure === self::DUPLICATE) {
                    if ($p->mpesa_receipt !== $transId) {
                        $this->markKept($fresh, $p->mpesa_receipt !== null ? 'second_payment' : 'prompt_mismatch');

                        return 'unmatched';
                    }
                    // Its own transaction, already credited by support's adjustment: linked, so no longer kept; route credits nothing.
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
                    // Settled on stkQuery alone, it takes this as its receipt and is not credited again (its credit
                    // keeps its day). Were it a second payment, the prompt's own transaction still reaches us (Pull)
                    // as second_payment; past 48h only the statement says, so support adopting it is alerted.
                    $p->forceFill($p->ledger_id !== null ? ['mpesa_receipt' => $transId]
                        : ['mpesa_receipt' => $transId, 'paid_at' => $p->paid_at ?? $fresh->paid_at, 'manual' => $manual ?? $p->manual])->save();
                    if ($p->ledger_id !== null) {
                        DB::afterCommit(fn () => $this->announce($p->refresh()));
                        if ($forRider !== null) {
                            $this->alertAdopted($p, $transId);
                        }
                    }
                } elseif ($p->ledger_id === null && $manual !== null && $p->failure !== self::DUPLICATE) {
                    $p->forceFill(['manual' => $manual])->save();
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
                    if ($existing->ledger_id === null && $manual !== null) {
                        $existing->forceFill(['manual' => $manual])->save();
                    }
                } else {
                    $paymentId = BodaCommissionPayment::create([
                        'brand' => $rider->brand, 'rider_id' => $rider->id, 'amount_cents' => (int) $fresh->amount_cents,
                        'phone' => Phone::msisdn((string) $fresh->msisdn), 'via' => BodaCommissionPayment::PAYBILL,
                        'status' => BodaCommissionPayment::PENDING, 'short_code' => $fresh->short_code,
                        'mpesa_receipt' => $transId, 'paid_at' => $fresh->paid_at, 'manual' => $manual,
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

        return self::inWindow($p, Carbon::parse((string) $row->paid_at, 'UTC')) ? $p : null;
    }

    /** Whether $paidAt falls while the prompt was on the phone, with clock slack either side. */
    private static function inWindow(BodaCommissionPayment $p, Carbon $paidAt): bool
    {
        $slack = self::PROMPT_WINDOW_SLACK_MINUTES;

        return $paidAt->betweenIncluded($p->created_at->copy()->subMinutes($slack), $p->created_at->copy()->addSeconds(self::promptSeconds())->addMinutes($slack));
    }

    /**
     * Whether a KP<id> row must not be matched apart from a prompt: as new while
     * its own prompt's transaction is unknown or is this one; or, landing on no
     * prompt (as new, or not its amount), while any prompt it could belong to is
     * unknown (an amount or id typed wrong), whatever the amount. The prompts in
     * the way are left in blocking().
     */
    private function kpRefused(object $row, string $brand, BodaRider $rider, bool $asNew): bool
    {
        $this->blocking = [];
        $own = $this->ownPrompt($row, $brand);
        if ($own !== null && $own->failure === self::DUPLICATE) {
            // Closed for good: its own transaction is the one it holds (linked, never credited); anything else is
            // a new payment only with --as-new (a plain match is kept, never credited).
            if (! $asNew && $own->mpesa_receipt === (string) $row->trans_id) {
                return false;
            }
            $own = null;
        }
        if ($asNew && $own !== null && ($own->ledger_id === null || $own->mpesa_receipt === null || $own->mpesa_receipt === (string) $row->trans_id)) {
            $this->blocking = [(int) $own->id];

            return true;
        }
        if ($asNew || $own === null) {
            $this->blocking = $this->unknownPrompts($row, $brand, (int) $rider->id);
        }

        return $this->blocking !== [];
    }

    /**
     * The prompts that stopped the last refused KP<id> match
     * (prompt_receipt_unknown): their own transaction must be found or closed first.
     *
     * @return list<int>
     */
    public function blocking(): array
    {
        return $this->blocking;
    }

    /**
     * For a KP<id> row: prompts of the rider credited or the one the id names, on
     * its shortcode, whose own transaction is unknown: settled without a receipt,
     * or open with no final answer; sent no more than 48h before it was paid
     * (Safaricom's time; any time for a row kept on no brand's URL). Empty for
     * any other account.
     *
     * @return list<int>
     */
    private function unknownPrompts(object $row, string $brand, ?int $riderId): array
    {
        $id = self::paymentIdFromAccount((string) $row->account);
        if ($id === null) {
            return [];
        }
        $riders = array_values(array_unique(array_filter([(int) $riderId,
            (int) BodaCommissionPayment::whereKey($id)->where('brand', $brand)->value('rider_id')])));

        return BodaCommissionPayment::where('brand', $brand)->where('via', BodaCommissionPayment::STK)->whereIn('rider_id', $riders)
            ->whereRaw("ltrim(coalesce(short_code, ''), '0') = ?", [ltrim(trim((string) $row->short_code), '0')])
            ->whereNull('mpesa_receipt')
            // A prompt's own transaction is paid while it is on the phone: one sent over Pull's 48h (+slack) before this was paid
            // can't be it. Only Safaricom's time counts (a brand's URL or Pull): a row kept on no brand's URL proves none.
            ->when($row->paid_at !== null && (string) $row->brand !== '', fn (Builder $q) => $q->where('created_at', '>', Carbon::parse((string) $row->paid_at, 'UTC')
                ->subHours(PaybillPull::MAX_HOURS)->subSeconds(PullTransactionImporter::MAX_CLOCK_DRIFT)))
            ->where(fn (Builder $q) => $q->whereNotNull('ledger_id')
                ->orWhere(fn (Builder $q) => $q->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->whereNull('answered_at')))
            ->orderBy('id')->pluck('id')->map(fn ($v): int => (int) $v)->all();
    }

    /**
     * Support's message for a refused KP<id> match.
     *
     * @param  list<int>  $ids
     */
    public static function blockedMessage(array $ids): string
    {
        $codes = BodaCommissionPayment::whereKey($ids)->pluck('short_code', 'id');
        $named = implode(', ', array_map(fn (int $id): string => "{$id} on ".($codes[$id] ?? '?'), $ids));

        return 'prompt_receipt_unknown: prompt(s) '.($ids === [] ? '?' : $named).' have no known transaction, so this may be one of theirs. '
            .'Settle each first: boda:settle-payment <id> (asks M-Pesa); its KP<id> payment kept, boda:match-paybill; within 48h, boda:ingest-paybill; '
            .'not on the statement, boda:settle-payment <id> --unpaid --statement-checked. Then retry.';
    }

    /**
     * The prompt a KP<id> payment could be the own transaction of, whatever its
     * time: same brand, amount and shortcode. Anything else is provably another payment.
     */
    private function ownPrompt(object $row, string $brand): ?BodaCommissionPayment
    {
        $id = self::paymentIdFromAccount((string) $row->account);
        $p = $id === null ? null : BodaCommissionPayment::whereKey($id)->where('brand', $brand)->where('via', BodaCommissionPayment::STK)->first();
        $code = ltrim(trim((string) $p?->short_code), '0');

        return $p !== null && (int) $p->amount_cents === (int) $row->amount_cents && $code !== '' && $code === ltrim(trim((string) $row->short_code), '0')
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

    /**
     * Support matched a KP<id> payment as the receipt of a prompt credited on
     * stkQuery without one. If it was a second payment, the statement shows
     * another KP<id> line: that one was never credited. Sent after commit.
     */
    private function alertAdopted(BodaCommissionPayment $p, string $transId): void
    {
        $this->alertPayment($p, 'boda.payment.receipt_adopted', 'high', 'Boda fee receipt adopted by support',
            "{$transId} matched as its receipt; it was credited on stkQuery without one. Another ".self::promptAccount($p).' line on the statement '
            ."= a 2nd payment never credited: super ledger adjustment, note 'fee payment {$p->id} <TransID>'.",
            ['trans_id' => $transId]);
    }

    /** Kept payments nobody resolved are alerted again each day, so none sits forgotten. */
    private function realertKept(): void
    {
        $rows = DB::table('boda_paybill_confirmations as c')->whereNull('c.payment_id')->whereNotNull('c.reason')
            ->whereNotIn('c.reason', [self::UNROUTED, self::DISMISSED])
            ->whereNotExists(fn ($q) => $q->from('platform_notifications as n')
                ->whereRaw("n.dedupe_key = 'boda.paybill.kept:' || c.trans_id")->where('n.occurred_at', '>=', now()->subDay()))
            ->orderBy('c.id')->limit(200)->get(['c.*']);
        foreach ($rows as $row) {
            $this->alertKept($row, (string) $row->reason);
        }
    }

    /** Support: a kept confirmation that is not a fee payment (e.g. another collection on a shared code). */
    public function dismissPaybill(string $transId): bool
    {
        return DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper(trim($transId)))->whereNull('payment_id')
            ->whereNotNull('reason')->where('reason', '<>', self::UNROUTED)->update(['reason' => self::DISMISSED, 'updated_at' => now()]) > 0;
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
    public function start(BodaRider $rider, int $shillings, #[\SensitiveParameter] ?string $phone, string $idempotencyKey): DispatchResult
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
            // Without Pull on the shortcode, a paid prompt whose answers were lost could never be proven.
            if ($this->client((string) $rider->brand) === null || ! self::pullRegistered((string) $rider->brand, $this->shortCode((string) $rider->brand))) {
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
    private function prompt(BodaRider $rider, BodaCommissionPayment $payment, int $shillings, #[\SensitiveParameter] string $msisdn): BodaCommissionPayment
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
        return self::callbackRoot().'/api/boda/commission/payments/'.$payment->callback_nonce.'/callback';
    }

    /**
     * Safaricom's verdict. Unauthenticated: a success is re-checked with stkQuery
     * before money moves, and the amount is the one we prompted for.
     *
     * @param  array<string, mixed>  $callback  Body.stkCallback
     */
    public function applyCallback(#[\SensitiveParameter] string $nonce, array $callback): ?BodaCommissionPayment
    {
        $payment = BodaCommissionPayment::where('callback_nonce', $nonce)->first();
        if ($payment === null) {
            return null;
        }
        // Only a body naming the checkout Daraja gave us counts. A send whose answer was
        // lost has none: its KP<id> C2B or support settles it, never a checkout the body names.
        if (! $this->ownCheckout($payment, $callback)) {
            Log::warning('boda commission callback: checkout missing or not the payment\'s, ignored', ['payment_id' => $payment->id]);

            return $payment;
        }
        if ($payment->isSettled()) {
            $this->lateReceipt($payment, $callback);

            return $payment->refresh();
        }

        $code = (string) ($callback['ResultCode'] ?? '');
        if ($code === '0') {
            $items = $this->items((array) ($callback['CallbackMetadata']['Item'] ?? []));
            $receipt = trim((string) ($items['MpesaReceiptNumber'] ?? ''));
            $paidAt = $this->timeOrNull($items['TransactionDate'] ?? null);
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
        if ((string) ($callback['ResultCode'] ?? '') !== '0' || ! $this->ownCheckout($payment, $callback)) {
            return;
        }
        $items = $this->items((array) ($callback['CallbackMetadata']['Item'] ?? []));
        $receipt = trim((string) ($items['MpesaReceiptNumber'] ?? ''));
        if ($receipt === '') {
            return;
        }
        if ($payment->mpesa_receipt !== null && $payment->mpesa_receipt !== $receipt) {
            $this->keepOtherReceipt($payment, $receipt, $items, $callback);

            return;
        }
        $updated = $payment->mpesa_receipt !== null ? 0 : BodaCommissionPayment::whereKey($payment->id)->whereNull('mpesa_receipt')
            ->whereNotExists(fn ($q) => $q->from('boda_commission_payments as o')->where('o.mpesa_receipt', $receipt))
            ->update(['mpesa_receipt' => $receipt, 'paid_at' => $this->timeOrNull($items['TransactionDate'] ?? null)]);
        if ($updated > 0) {
            $this->announce($payment->refresh());
        }
        // Another transaction was adopted as its receipt meanwhile: this one is a second payment.
        $held = $payment->refresh()->mpesa_receipt;
        if ($held !== null && $held !== $receipt) {
            $this->keepOtherReceipt($payment, $receipt, $items, $callback);

            return;
        }
        $other = $held === null ? BodaCommissionPayment::where('mpesa_receipt', $receipt)->whereKeyNot($payment->id)->first() : null;
        if ($other !== null && $other->ledger_id !== null && $payment->ledger_id !== null) {
            // Settled receipt-less here and its own transaction credited again on another payment.
            Log::error('boda commission: one M-Pesa transaction credited on two payments', ['payment_id' => $payment->id, 'other_id' => $other->id]);
            $this->alertPayment($payment, 'boda.payment.double_credit', 'critical', 'Boda fee payment credited twice',
                "the callback names {$receipt}, which is credited as payment {$other->id}. Check {$receipt} on the statement; if it is this prompt's, reverse one.", ['other_payment_id' => (int) $other->id, 'receipt' => $receipt]);

            return;
        }
        // Its own transaction kept unlinked (e.g. without a time) is this payment's confirmation.
        if ($payment->refresh()->mpesa_receipt === $receipt) {
            $row = DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper($receipt))->whereNull('payment_id')
                ->where('brand', (string) $payment->brand)->whereIn('reason', ['prompt_settled_unverified', 'prompt_mismatch', self::UNROUTED])->first();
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
        if (preg_match('/^[A-Z0-9]{1,32}$/', $transId) !== 1 || $transId === strtoupper((string) $payment->mpesa_receipt)) {
            return;
        }
        if (BodaCommissionPayment::where('mpesa_receipt', $transId)->exists()) {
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
            $this->alertKept((object) $row, $row['reason']);
        }
    }

    /** @param  array<string, mixed>  $callback */
    private function ownCheckout(BodaCommissionPayment $payment, array $callback): bool
    {
        $checkout = trim((string) ($callback['CheckoutRequestID'] ?? ''));

        return $payment->rail_reference !== null && $checkout !== '' && hash_equals((string) $payment->rail_reference, $checkout);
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
        $answer = $this->clientFor($payment)?->stkQuery((string) $payment->rail_reference);
        $this->noteAnswer($payment, $answer);

        return is_array($answer) && (string) ($answer['ResultCode'] ?? '') === '0';
    }

    /**
     * answered_at: Daraja's final no. "Still processing", 1037 or a 0 whose settle
     * failed are not an answer a prompt may close on.
     *
     * @param  array<string, mixed>|null  $answer
     */
    private function noteAnswer(BodaCommissionPayment $payment, ?array $answer): string
    {
        $code = is_array($answer) ? trim((string) ($answer['ResultCode'] ?? '')) : '';
        if ($code !== '') {
            BodaCommissionPayment::whereKey($payment->id)->update(['query_code' => mb_substr($code, 0, 16)]
                + (in_array($code, self::FINAL_QUERY_CODES, true) ? ['answered_at' => now()] : []));
        }
        // 400.*: the request itself refused (passkey, shortcode, checkout); not a rate limit or an expired token.
        // Only inside the lookback: Daraja may refuse to look up a checkout that old.
        if (is_array($answer) && $code === '' && str_starts_with(trim((string) ($answer['errorCode'] ?? '')), '400.')
            && $payment->created_at?->gte(now()->subHours(self::lookbackHours()))) {
            $this->alertQueryRefused($payment, (string) $answer['errorCode']);
        }

        return $code;
    }

    /** stkQuery refused outright (400.* errorCode: passkey, shortcode): config, not "still processing". Hourly per code. */
    private function alertQueryRefused(BodaCommissionPayment $payment, string $errorCode): void
    {
        $brand = (string) $payment->brand;
        $code = (string) ($payment->short_code ?? '');
        $errorCode = mb_substr(preg_replace('/[^A-Za-z0-9.]/', '', $errorCode) ?? '', 0, 32);
        Log::error('boda commission: stkQuery refused', ['brand' => $brand, 'short_code' => $code, 'error_code' => $errorCode]);
        $this->alert(new PlatformEvent(
            event: 'boda.payment.query_refused',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee prompts cannot be verified',
            summary: "M-Pesa refuses stkQuery on {$brand} shortcode {$code} ({$errorCode}), so paid prompts whose callback was lost are not settled. Check the passkey and the Daraja app's keys for that shortcode.",
            brand: $brand,
            subject: ['type' => 'boda_commission_payment', 'id' => (int) $payment->id],
            data: ['short_code' => $code, 'error_code' => $errorCode],
            dedupeKey: "boda.payment.query_refused:{$brand}:{$code}",
            windowMinutes: 60,
        ));
    }

    /**
     * Credit a verified payment once: ledger entry, completion and day settlement
     * commit together. Returns whether this call settled it. $manual: support's
     * command that made the credit (daily reconciliation lists it).
     */
    public function settle(BodaCommissionPayment $payment, ?string $receipt, ?Carbon $paidAt, string $via, ?string $manual = null): bool
    {
        $settled = DB::transaction(function () use ($payment, $receipt, $paidAt, $via, $manual): bool {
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
                // Safaricom's time only (Pull's backstop reads it); completed_at says when it settled.
                'paid_at' => $fresh->paid_at ?? $paidAt,
                'completed_at' => now(),
                'manual' => $fresh->manual ?? $manual,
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
     * A send no callback can claim (no checkout) is marked unconfirmed and support
     * hears. A prompt closes unpaid only on a final stkQuery code (never on Pull);
     * past the lookback one without it, or holding a receipt never confirmed, is
     * marked and alerted (asked again only if it holds a receipt). A KP<id> C2B
     * still settles any of them.
     * Run after recover(), so nothing closes before it was last asked.
     */
    public function expire(): int
    {
        $this->closeUnconfirmed();
        $this->closePastLookback();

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

    /** Sends whose push answer was lost and no callback can name: left open (timed out), marked for support. */
    private function closeUnconfirmed(): void
    {
        $ids = BodaCommissionPayment::where('via', BodaCommissionPayment::STK)->whereNull('ledger_id')->whereNull('mpesa_receipt')->whereNull('rail_reference')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->whereNull('failure')
            ->where('created_at', '<', now()->subMinutes(self::unclaimedMinutes()))->orderBy('id')->limit(500)->pluck('id');
        foreach ($ids as $id) {
            $kept = DB::table('boda_paybill_confirmations')->whereNull('payment_id')->whereRaw('upper(account) like ?', ['%'.$id])->get()
                ->filter(fn (object $r): bool => self::paymentIdFromAccount((string) $r->account) === (int) $id);
            if ($kept->contains(fn (object $r): bool => $r->reason === self::UNROUTED)) {
                continue; // its own C2B is still being routed: recovery lands it
            }
            if (BodaCommissionPayment::whereKey($id)->whereNull('ledger_id')->whereNull('mpesa_receipt')->whereNull('rail_reference')
                ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->whereNull('failure')
                ->update(['status' => BodaCommissionPayment::TIMED_OUT, 'failure' => self::UNCONFIRMED]) > 0) {
                $p = BodaCommissionPayment::findOrFail($id);
                $this->announce($p);
                $code = trim((string) $p->short_code);
                $pulled = in_array(ltrim($code, '0'), array_map(fn (string $c): string => ltrim($c, '0'), $this->pullShortCodes((string) $p->brand)), true)
                    && self::pullRegistered((string) $p->brand, $code) && ! PaybillPull::blind((string) $p->brand, $code);
                $this->alertPayment($p, 'boda.payment.unconfirmed', 'high', 'Boda fee prompt unconfirmed',
                    'no checkout; '.($pulled ? 'Pull finds it if paid (48h).' : "Pull does not cover {$code} (ingest-paybill).").self::statementSteps($p),
                    ['kept_trans_ids' => $kept->pluck('trans_id')->values()->all(), 'short_code' => $code, 'steps' => self::statementSteps($p)]);
            }
        }
    }

    /** Past the lookback: close what Daraja answered about, mark and alert what it never confirmed. */
    private function closePastLookback(): void
    {
        $old = fn () => BodaCommissionPayment::where('via', BodaCommissionPayment::STK)->whereNull('ledger_id')
            ->where('created_at', '<', now()->subHours(self::lookbackHours()));

        $receipts = $old()->whereNotNull('mpesa_receipt')->whereRaw("coalesce(failure, '') not in (?, ?)", [self::UNVERIFIED_RECEIPT, self::DUPLICATE])
            ->orderBy('id')->limit(500)->pluck('id');
        foreach ($receipts as $id) {
            if (BodaCommissionPayment::whereKey($id)->whereNull('ledger_id')->whereNotNull('mpesa_receipt')
                ->whereRaw("coalesce(failure, '') not in (?, ?)", [self::UNVERIFIED_RECEIPT, self::DUPLICATE])
                ->update(['failure' => self::UNVERIFIED_RECEIPT]) > 0) {
                $p = BodaCommissionPayment::findOrFail($id);
                Log::error('boda commission: a callback receipt never confirmed by Daraja past the lookback', ['payment_id' => $p->id]);
                $this->alertPayment($p, 'boda.payment.unverified_receipt', 'critical', 'Boda fee payment not confirmed',
                    "callback named {$p->mpesa_receipt}, never confirmed; settle-payment {$p->id} asks again."
                    .self::statementSteps($p, (string) $p->mpesa_receipt).' Absent: leave it.',
                    ['receipt' => $p->mpesa_receipt, 'steps' => self::statementSteps($p, (string) $p->mpesa_receipt)]);
            }
        }

        $open = fn () => $old()->whereNull('mpesa_receipt')->whereNotNull('rail_reference')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT]);
        // Daraja said a final no: closed, and support hears.
        foreach ($open()->whereNotNull('answered_at')->orderBy('id')->limit(500)->pluck('id') as $id) {
            if (BodaCommissionPayment::whereKey($id)->whereNull('ledger_id')->whereNull('mpesa_receipt')->whereNotNull('answered_at')
                ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])
                ->update(['status' => BodaCommissionPayment::FAILED, 'failure' => 'other']) > 0) {
                $p = BodaCommissionPayment::findOrFail($id);
                $this->announce($p);
                $this->alertPayment($p, 'boda.payment.closed_past_lookback', 'high', 'Boda fee prompt closed',
                    'M-Pesa refused this prompt and it is closed past the '.self::lookbackHours().'h lookback. If the statement shows it paid: its kept KP<id> payment with boda:match-paybill;'.self::statementSteps($p), ['steps' => self::statementSteps($p)]);
            }
        }
        // No final stkQuery answer (non-final code, none at all): never closed, no longer asked; support decides.
        $marked = [];
        foreach ($open()->whereNull('answered_at')->whereNull('failure')->orderBy('id')->limit(500)->pluck('id') as $id) {
            if (BodaCommissionPayment::whereKey($id)->whereNull('ledger_id')->whereNull('mpesa_receipt')->whereNull('answered_at')->whereNull('failure')
                ->update(['failure' => self::UNANSWERED]) > 0) {
                $p = BodaCommissionPayment::findOrFail($id);
                Log::warning('boda commission: no final stkQuery answer past the lookback, left open', ['payment_id' => $p->id]);
                $marked[(string) $p->brand][] = (int) $p->id;
            }
        }
        foreach ($marked as $brand => $ids) {
            $this->alertUnanswered((string) $brand, $ids);
        }
    }

    /** What support does with a prompt found, or not, on the statement past Pull's 48h. */
    private static function statementSteps(BodaCommissionPayment $p, string $transId = '<TransID>'): string
    {
        $from = self::bookableFrom($p->created_at)->setTimezone('Africa/Nairobi')->format('m-d H:i');

        return " Paid, none credited after {$from}: settle-payment {$p->id} --adjusted --trans-id={$transId} --statement-checked."
            .($p->failure === self::UNCONFIRMED ? ' Not paid: --unpaid --statement-checked.' : '');
    }

    /** @param  list<int>  $ids  newly marked unanswered */
    private function alertUnanswered(string $brand, array $ids): void
    {
        $open = BodaCommissionPayment::where('brand', $brand)->where('failure', self::UNANSWERED)->whereNull('ledger_id')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->count();
        $steps = 'paid past 48h: settle-payment <id> --adjusted --trans-id=<TransID> --statement-checked; absent: --unpaid --statement-checked.';
        $this->alert(new PlatformEvent(
            event: 'boda.payment.unanswered',
            severity: 'high',
            class: 'alert',
            title: 'Boda fee prompts never answered',
            summary: count($ids)." {$brand} prompt(s) with no final stkQuery answer in ".self::lookbackHours()."h ({$open} open, e.g. {$ids[0]}). Each: settle-payment <id> asks; {$steps}",
            brand: $brand,
            subject: ['type' => 'boda_commission_payment', 'id' => 'unanswered'],
            data: ['payment_ids' => array_slice($ids, 0, 50), 'open' => $open, 'steps' => 'Its KP<id> payment kept: boda:match-paybill; '.$steps],
            dedupeKey: 'boda.payment.unanswered:'.$brand,
            windowMinutes: 1440,
        ));
    }

    /** @param  array<string, mixed>  $data */
    private function alertPayment(BodaCommissionPayment $p, string $event, string $severity, string $title, string $why, array $data): void
    {
        $amount = CommissionPolicy::kes((int) $p->amount_cents);
        $this->alert(new PlatformEvent(
            event: $event,
            severity: $severity,
            class: 'alert',
            title: $title,
            summary: "Payment {$p->id} (".self::promptAccount($p).", KES {$amount}, rider {$p->rider_id}): {$why}",
            brand: (string) $p->brand,
            subject: ['type' => 'boda_commission_payment', 'id' => (int) $p->id],
            data: ['payment_id' => (int) $p->id, 'account' => self::promptAccount($p), 'amount' => $amount, 'rider_id' => (int) $p->rider_id] + $data,
            dedupeKey: $event.':'.$p->id,
            windowMinutes: 1440,
        ));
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

        $this->realertKept();

        // Confirmed by Safaricom but not settled (settling failed): the confirmation is the proof, no query needed.
        $proven = DB::table('boda_paybill_confirmations as c')->join('boda_commission_payments as p', 'p.id', '=', 'c.payment_id')
            ->whereNull('p.ledger_id')->whereRaw("coalesce(p.failure, '') <> ?", [self::DUPLICATE])->where('c.updated_at', '<', $now->copy()->subMinute())
            ->orderBy('c.id')->limit(200)->get(['c.*']);
        foreach ($proven as $row) {
            try {
                $out['recovered'] += (int) ($this->route($row, null) === 'settled');
            } catch (\Throwable $e) {
                $out['failures']++;
                Log::error('boda paybill: settling failed again, continuing', ['trans_id' => $row->trans_id, 'exception' => $e::class]);
            }
        }

        // Past the lookback a prompt is never re-asked: only one never asked yet (once), or holding a receipt,
        // a few per run behind fresh ones. The rest are marked and alerted (closePastLookback); support asks.
        $lookback = $now->copy()->subHours(self::lookbackHours());
        $due = fn () => BodaCommissionPayment::whereNull('ledger_id')->where('via', BodaCommissionPayment::STK)->whereNotNull('rail_reference')
            ->whereRaw("coalesce(failure, '') <> ?", [self::DUPLICATE])
            ->where(fn (Builder $q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('status', BodaCommissionPayment::PENDING)
                    ->where('created_at', '<', $now->copy()->subSeconds((int) config('boda.commission_payments.expire_seconds', 150))))
                ->orWhere('status', BodaCommissionPayment::TIMED_OUT)
                ->orWhere(fn (Builder $q) => $q->whereNotNull('mpesa_receipt')->whereIn('status', [BodaCommissionPayment::FAILED, BodaCommissionPayment::CANCELLED])))
            ->orderByRaw('next_check_at asc nulls first')->orderByDesc('id');
        $rows = $due()->where('created_at', '>=', $lookback)->limit(200)->get()->concat(
            $due()->where('created_at', '<', $lookback)->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('checks', 0)->whereNull('query_code'))->orWhereNotNull('mpesa_receipt'))
                ->limit(self::PAST_LOOKBACK_ASKS)->get());

        $started = microtime(true);
        foreach ($rows as $payment) {
            if (microtime(true) - $started >= self::RECOVERY_BUDGET_SECONDS) {
                $out['deferred']++;

                continue;
            }
            try {
                $outcome = $this->ask($payment, 'stk_recovery');
                $out['recovered'] += (int) ($outcome === 'settled');
                $out['closed'] += (int) ($outcome === 'closed');
                if (in_array($outcome, ['no_answer', 'open', 'no_credentials'], true)) {
                    $this->backOff($payment);
                }
            } catch (\Throwable $e) {
                $out['failures']++;
                $this->backOff($payment);
                Log::error('boda commission: recovery failed for one payment, continuing', ['payment_id' => $payment->id, 'exception' => $e::class]);
            }
        }

        return $out;
    }

    /**
     * One stkQuery on the shortcode the prompt went out on: 0 settles, a final
     * refusal closes a row holding no receipt.
     *
     * @return string settled|closed|open|no_answer|no_credentials
     */
    private function ask(BodaCommissionPayment $payment, string $via): string
    {
        $client = $this->clientFor($payment);
        if ($client === null) {
            $this->alertNoCredentials($payment);

            return 'no_credentials';
        }
        $code = $this->noteAnswer($payment, $client->stkQuery((string) $payment->rail_reference));
        if ($code === '0') {
            return $this->settle($payment, null, null, $via) || $payment->refresh()->isSettled() ? 'settled' : 'open';
        }
        if (in_array($code, self::FINAL_QUERY_CODES, true) && $payment->mpesa_receipt === null) {
            $before = $payment->status;
            $this->fail($payment, $code);
            if ($payment->refresh()->status !== $before) {
                return 'closed';
            }
        }

        return $code === '' ? 'no_answer' : 'open';
    }

    /** A prompt on a shortcode with no credentials can never be verified: support hears, once an hour per code. */
    private function alertNoCredentials(BodaCommissionPayment $payment): void
    {
        $brand = (string) $payment->brand;
        $code = (string) ($payment->short_code ?? '');
        Log::error('boda commission: no Daraja credentials for the payment shortcode', ['payment_id' => $payment->id, 'brand' => $brand]);
        $this->alert(new PlatformEvent(
            event: 'boda.payment.no_credentials',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee prompts cannot be verified',
            summary: "Fee prompts sent on shortcode {$code} cannot be checked with M-Pesa: no credentials for it (e.g. payment {$payment->id}). Restore its passkey in previous_short_codes.",
            brand: $brand,
            subject: ['type' => 'boda_commission_payment', 'id' => (int) $payment->id],
            data: ['payment_id' => (int) $payment->id, 'short_code' => $code],
            dedupeKey: "boda.payment.no_credentials:{$brand}:{$code}",
            windowMinutes: 60,
        ));
    }

    /**
     * Support: ask Daraja again about one prompt and settle it the normal way.
     *
     * @return BodaCommissionPayment|string not_found|not_stk|no_checkout|duplicate|no_credentials|no_answer|open
     */
    public function settleByQuery(int $id): BodaCommissionPayment|string
    {
        $payment = BodaCommissionPayment::find($id);
        if ($payment === null) {
            return 'not_found';
        }
        if ($payment->via !== BodaCommissionPayment::STK) {
            return 'not_stk';
        }
        if ($payment->isSettled()) {
            return $payment;
        }
        if ($payment->failure === self::DUPLICATE) {
            return 'duplicate';
        }
        if ($payment->rail_reference === null) {
            return 'no_checkout';
        }
        $outcome = $this->ask($payment, 'stk_support');

        return in_array($outcome, ['settled', 'closed'], true) ? $payment->refresh() : $outcome;
    }

    /**
     * Support: the statement shows no transaction for this prompt's KP<id>. Closes
     * an open prompt holding no receipt, so its own transaction is no longer
     * unknown (a KP<id> booking stops being refused for it). Its C2B still settles it.
     *
     * @return BodaCommissionPayment|string not_found|not_stk|settled|holds_receipt|not_open
     */
    public function closeUnpaid(int $id): BodaCommissionPayment|string
    {
        $payment = BodaCommissionPayment::find($id);
        if ($payment === null || $payment->via !== BodaCommissionPayment::STK) {
            return $payment === null ? 'not_found' : 'not_stk';
        }
        if ($payment->isSettled() || $payment->mpesa_receipt !== null) {
            return $payment->isSettled() ? 'settled' : 'holds_receipt';
        }
        if (BodaCommissionPayment::whereKey($id)->whereNull('ledger_id')->whereNull('mpesa_receipt')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])
            ->update(['status' => BodaCommissionPayment::FAILED, 'failure' => self::STATEMENT_UNPAID]) === 0) {
            return 'not_open';
        }
        Log::info('boda commission: prompt closed by support, not on the statement', ['payment_id' => $id]);
        $this->announce($payment->refresh());

        return $payment;
    }

    /**
     * Support: a prompt every automated path missed, found on the statement past
     * Pull's 48h as $transId. In one transaction under the rider money lock (the
     * order settle() takes): credits its amount by an adjustment tied to the
     * payment, and closes it as duplicate holding $transId, so no stkQuery, copy
     * or match of that transaction credits it again.
     *
     * @return BodaCommissionPayment|string invalid|not_found|not_stk|settled|not_open|within_pull|other_receipt|receipt_taken
     */
    public function closeAdjusted(int $id, string $transId): BodaCommissionPayment|string
    {
        $transId = strtoupper(trim($transId));
        if (preg_match('/^[A-Z0-9]{1,32}$/', $transId) !== 1) {
            return 'invalid';
        }
        $riderId = BodaCommissionPayment::whereKey($id)->value('rider_id');
        if ($riderId === null) {
            return 'not_found';
        }
        $result = DB::transaction(function () use ($id, $transId, $riderId): BodaCommissionPayment|string {
            $this->ledger->lockRider((int) $riderId);
            $p = BodaCommissionPayment::whereKey($id)->lockForUpdate()->first();
            if ($p->via !== BodaCommissionPayment::STK) {
                return 'not_stk';
            }
            if ($p->isSettled()) {
                return 'settled';
            }
            if ($p->failure === self::DUPLICATE) {
                return 'not_open';
            }
            if (self::bookableFrom($p->created_at)->gt(now())) {
                return 'within_pull';
            }
            if ($p->mpesa_receipt !== null && $p->mpesa_receipt !== $transId) {
                return 'other_receipt';
            }
            if (BodaCommissionPayment::where('mpesa_receipt', $transId)->whereKeyNot($p->id)->exists()) {
                return 'receipt_taken';
            }
            $amount = CommissionPolicy::kes((int) $p->amount_cents);
            $this->ledger->record((int) $p->rider_id, BodaRiderLedgerEntry::ADJUSTMENT, $amount, self::adjustedReference((int) $p->id), note: "fee payment {$p->id} {$transId}");
            $entryId = (int) BodaRiderLedgerEntry::where('reference', self::adjustedReference((int) $p->id))->value('id');
            $was = $p->failure;
            $p->forceFill(['status' => BodaCommissionPayment::FAILED, 'failure' => self::DUPLICATE, 'mpesa_receipt' => $transId])->save();
            $this->ledger->settle((int) $p->rider_id);
            AuditLogger::record('boda.fee_prompt.closed_adjusted', [
                'payment_id' => (int) $p->id, 'rider_id' => (int) $p->rider_id, 'amount' => $amount, 'trans_id' => $transId,
                'was' => $was, 'ledger_entry_id' => $entryId,
            ], subject: ['type' => 'boda_commission_payment', 'id' => (string) $p->id], brand: (string) $p->brand);

            return $p;
        });
        if ($result instanceof BodaCommissionPayment) {
            Log::info('boda commission: prompt credited by adjustment and closed', ['payment_id' => $id]);
            $this->announce($result->refresh());
        }

        return $result;
    }

    /** The ledger reference of the adjustment that credited a prompt closed --adjusted. */
    public static function adjustedReference(int $paymentId): string
    {
        return 'commission_payment:'.$paymentId.':adjusted';
    }

    /**
     * Payments support credited by hand: marked manual by match-paybill or
     * book-paybill, or linked to a booking support typed.
     */
    public static function manualCredits(): Builder
    {
        return BodaCommissionPayment::whereNotNull('ledger_id')->where(fn (Builder $q) => $q->whereNotNull('manual')
            ->orWhereExists(fn ($s) => $s->from('boda_paybill_confirmations as c')->whereColumn('c.payment_id', 'boda_commission_payments.id')
                ->whereRaw("c.payload->>'Source' = 'support'")));
    }

    /** The ledger reference of a manual credit's reversal. */
    public static function reversalReference(int $paymentId): string
    {
        return 'commission_payment:'.$paymentId.':reversal';
    }

    /**
     * Support: undo a manual credit found wrong on the statement (a TransID or
     * amount typed wrong, the wrong rider). Appends one -amount adjustment, once
     * per payment, and re-settles the rider's days; nothing is deleted or edited.
     *
     * @return BodaRiderLedgerEntry|string not_found|not_manual|already_reversed
     */
    public function reverseManualCredit(int $id, #[\SensitiveParameter] string $reason): BodaRiderLedgerEntry|string
    {
        $payment = BodaCommissionPayment::find($id);
        if ($payment === null) {
            return 'not_found';
        }
        if (! self::manualCredits()->whereKey($id)->exists() && ! BodaRiderLedgerEntry::where('reference', self::adjustedReference($id))->exists()) {
            return 'not_manual';
        }
        $reference = self::reversalReference((int) $payment->id);

        return DB::transaction(function () use ($payment, $reason, $reference): BodaRiderLedgerEntry|string {
            $this->ledger->lockRider((int) $payment->rider_id);
            if (! $this->ledger->record((int) $payment->rider_id, BodaRiderLedgerEntry::ADJUSTMENT, -CommissionPolicy::kes((int) $payment->amount_cents),
                $reference, note: 'reversal of fee payment '.$payment->id)) {
                return 'already_reversed';
            }
            $this->ledger->settle((int) $payment->rider_id);
            AuditLogger::record('boda.fee_credit.reversed', [
                'payment_id' => (int) $payment->id, 'rider_id' => (int) $payment->rider_id, 'amount' => CommissionPolicy::kes((int) $payment->amount_cents),
                'trans_id' => $payment->mpesa_receipt, 'manual' => $payment->manual, 'reason' => mb_substr(trim($reason), 0, 255),
            ], subject: ['type' => 'boda_commission_payment', 'id' => (string) $payment->id], brand: (string) $payment->brand);
            Log::warning('boda commission: manual fee credit reversed', ['payment_id' => $payment->id]);

            return BodaRiderLedgerEntry::where('reference', $reference)->firstOrFail();
        });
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
            'failure' => in_array($p->status, [BodaCommissionPayment::FAILED, BodaCommissionPayment::CANCELLED], true) ? (in_array($p->failure, self::PUBLIC_FAILURES, true) ? $p->failure : 'other') : null,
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

    /** Daraja's Nairobi wall-clock YmdHis, or null: never a made-up time (Pull judges its clock on these). */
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
}
