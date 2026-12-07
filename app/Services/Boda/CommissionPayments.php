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

    /** Kept: Safaricom's copy of a payment support booked by hand under another TransID that Safaricom never confirmed. */
    private const BOOKED_TWIN = 'booked_twin';

    /** How near in time a Safaricom copy must be to a support booking of the same rider and amount to be held as its twin. */
    private const TWIN_MINUTES = 60;

    /** What the app may show as failure; anything internal reads as other. */
    private const PUBLIC_FAILURES = ['cancelled', 'not_enough_money', 'wrong_pin', 'phone_busy', 'other'];

    /** @var list<int> */
    private array $blocking = [];

    /** @var list<string> */
    private array $duplicates = [];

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

        return self::sharedShortCodes($brand) === [] && ($stk || self::paybillShown($brand));
    }

    /**
     * The brand's shortcodes another brand also lists. Safaricom keeps one URL per
     * shortcode, so a payment there lands under whichever brand registered last:
     * neither collects on it until config is fixed (alerted by the hourly Pull).
     *
     * @return list<string>
     */
    public static function sharedShortCodes(string $brand): array
    {
        $self = app(self::class);
        $mine = $self->paybillShortCodes($brand);
        $shared = [];
        foreach (array_keys((array) config('boda.commission_payments.brands', [])) as $other) {
            if ((string) $other !== $brand) {
                $shared = [...$shared, ...array_intersect($mine, $self->paybillShortCodes((string) $other))];
            }
        }

        return array_values(array_unique($shared));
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
            && self::paybillRegistered($brand) && self::pullRegistered($brand, $code) && self::sharedShortCodes($brand) === [];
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
        $inserted = DB::table('boda_paybill_confirmations')->insertOrIgnore([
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
        $row = DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->first();
        if ($inserted === 0 && $row !== null && ($fields['Source'] ?? null) !== 'support') {
            $this->checkBooked($row, $fields);
        }

        return $row;
    }

    /**
     * Safaricom's copy (live C2B or Pull) of a TransID support booked by hand: the
     * typed copy was kept (and maybe credited) first. Marks the TransID real, and
     * any difference is alerted, never silent. No-op for any other kept row.
     *
     * @param  array<string, mixed>  $fields
     */
    public function checkBooked(object $row, array $fields): void
    {
        if (! self::isBooking($row)) {
            return;
        }
        DB::table('boda_paybill_confirmations')->where('id', $row->id)->whereNull('safaricom_at')->update(['safaricom_at' => now()]);
        $norm = fn ($v): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $v));
        $differs = array_keys(array_filter([
            'amount' => (int) $row->amount_cents !== max(0, CommissionPolicy::cents((float) ($fields['TransAmount'] ?? 0))),
            'short_code' => ltrim(trim((string) $row->short_code), '0') !== ltrim(trim((string) ($fields['BusinessShortCode'] ?? '')), '0'),
            'account' => $norm($row->account) !== $norm(mb_substr(trim((string) ($fields['BillRefNumber'] ?? '')), 0, 64)),
        ]));
        if ($differs === []) {
            return;
        }
        Log::error('boda paybill: the Safaricom copy differs from the one support booked', ['trans_id' => $row->trans_id, 'fields' => $differs]);
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.booked_mismatch',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee payment booked wrong',
            summary: "M-Pesa {$row->trans_id} was booked by support with a different ".implode(', ', $differs).' than Safaricom later confirmed'
                .($row->payment_id !== null ? " (payment {$row->payment_id})" : '').'. Check the statement and correct the rider ledger.',
            brand: (string) $row->brand !== '' ? (string) $row->brand : null,
            subject: ['type' => 'boda_paybill', 'id' => (string) $row->trans_id],
            data: ['trans_id' => (string) $row->trans_id, 'fields' => $differs, 'payment_id' => $row->payment_id],
            dedupeKey: 'boda.paybill.booked_mismatch:'.$row->trans_id,
            windowMinutes: 1440,
        ));
    }

    /** A kept row support booked by hand (boda:book-paybill), not Safaricom's copy. */
    private static function isBooking(object $row): bool
    {
        return (json_decode((string) $row->payload, true)['Source'] ?? null) === 'support';
    }

    /** A TransID only support vouches for: booked by hand, no Safaricom copy of it seen since (maybe typed wrong). */
    private function bookedOnly(?string $transId): bool
    {
        $row = $transId === null ? null : DB::table('boda_paybill_confirmations')->where('trans_id', strtoupper($transId))->whereNull('safaricom_at')->first();

        return $row !== null && self::isBooking($row);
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
     * nor its shortcode proves the money reached us.
     */
    public function matchPaybill(string $transId, BodaRider $rider, bool $asNew = false, bool $anyShortCode = false, bool $statementChecked = false): BodaCommissionPayment|string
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
        // Kept unlinked under another brand on a code this brand lists too (shared shortcode), or on no brand's
        // URL for a code this brand had: support's say-so re-brands it.
        $rebrand = (string) $row->brand !== $brand && $row->payment_id === null && ($listed || ((string) $row->brand === '' && $known));
        if (((string) $row->brand !== '' && (string) $row->brand !== $brand && ! $rebrand) || ! $codeOk || (int) $row->amount_cents <= 0) {
            return 'other_brand';
        }
        if ($row->payment_id !== null && BodaCommissionPayment::whereKey($row->payment_id)->whereNotNull('ledger_id')->exists()) {
            return 'already_matched';
        }
        $own = $this->ownPrompt($row, $brand);
        if ($own !== null && $own->failure === self::DUPLICATE) {
            // Closed for good, its own money on another payment: anything paid to KP<id> is a new payment.
            $asNew = $asNew || (int) $own->rider_id === (int) $rider->id;
            $own = null;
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

        $outcome = $this->route($row, $rider, $asNew);
        $paymentId = DB::table('boda_paybill_confirmations')->where('id', $row->id)->value('payment_id');
        if ($paymentId === null) {
            return $outcome;
        }
        $payment = BodaCommissionPayment::findOrFail($paymentId);

        return (int) $payment->rider_id === (int) $rider->id ? $payment : 'other_rider';
    }

    /**
     * Support: record a payment found on the statement (statement checked), then
     * match it as match-paybill does. Never gated on Pull's health: refused when
     * Safaricom's own copy is held (kept row, kept body) or it is credited, and,
     * credited as new, while the rider has a payment of that amount near that time
     * it may be typed wrong from (possible_duplicate; --as-new once both are seen).
     * The unique TransID keeps it to one credit; a KP payment lands on its prompt.
     */
    public function bookPaybill(string $brand, string $transId, float $amount, string $shortCode, string $account, Carbon $paidAt, ?BodaRider $rider, bool $asNew = false): BodaCommissionPayment|string
    {
        $transId = strtoupper(trim($transId));
        if (preg_match('/^[A-Z0-9]{1,32}$/', $transId) !== 1 || CommissionPolicy::cents($amount) <= 0) {
            return 'invalid';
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
        if (DB::table('boda_paybill_confirmations')->where('trans_id', $transId)->exists()) {
            return 'already_kept'; // its own copy wins: boda:match-paybill
        }
        if (DB::table('mpesa_logs')->where('trans_id', $transId)->where('ip_address', 'like', 'boda-c2b:%')->exists()) {
            return 'in_log'; // boda:ingest-paybill --from-log
        }
        if (BodaCommissionPayment::where('mpesa_receipt', $transId)->whereNotNull('ledger_id')->exists()) {
            return 'already_credited';
        }
        if ($rider === null) {
            $promptId = self::paymentIdFromAccount($account);
            $riderId = $promptId !== null ? BodaCommissionPayment::whereKey($promptId)->where('brand', $brand)->value('rider_id') : self::riderIdFromAccount($account);
            $rider = $riderId === null ? null : BodaRider::whereKey($riderId)->where('brand', $brand)->first();
        }
        if ($rider === null || (string) $rider->brand !== $brand) {
            return 'no_rider';
        }
        // Refused before anything is kept, so a mistyped booking leaves no row behind.
        $typed = (object) ['brand' => $brand, 'trans_id' => $transId, 'account' => trim($account), 'amount_cents' => CommissionPolicy::cents($amount),
            'short_code' => trim($shortCode), 'paid_at' => $paidAt->copy()->utc()->toDateTimeString(), 'payload' => json_encode(['Source' => 'support'])];
        if ($this->kpRefused($typed, $brand, $rider, $asNew)) {
            return 'prompt_receipt_unknown';
        }
        $own = $this->ownPrompt($typed, $brand);
        if (! $asNew && ($own === null || $own->failure === self::DUPLICATE)
            && ($this->duplicates = $this->possibleDuplicates($rider, (int) $typed->amount_cents, $paidAt)) !== []) {
            return 'possible_duplicate'; // credited as new, it may be one of these typed wrong: --as-new once the statement shows both
        }
        $row = $this->keep($brand, [
            'TransactionType' => 'Pay Bill', 'TransID' => $transId, 'TransTime' => $paidAt->copy()->setTimezone('Africa/Nairobi')->format('YmdHis'),
            'TransAmount' => number_format($amount, 2, '.', ''), 'BusinessShortCode' => trim($shortCode), 'BillRefNumber' => trim($account),
            'Source' => 'support', 'BookedAt' => now()->toIso8601String(),
        ], 'manual');
        if ($row === null) {
            return 'invalid';
        }

        return $this->matchPaybill($transId, $rider, $asNew, ! $listed, statementChecked: true);
    }

    /**
     * Route a kept confirmation to the one payment row it belongs to and settle it.
     * Re-entrant: a link already made is followed, never made again. $forRider is
     * support naming the rider (match-paybill); null is Safaricom's delivery.
     */
    private function route(object $row, ?BodaRider $forRider, bool $asNew = false): string
    {
        if ($row->payment_id === null && $forRider === null && in_array($row->reason, [self::DISMISSED, self::BOOKED_TWIN], true)) {
            // Support decided it, or holds it as a booking's twin: a later copy never undoes that; match-paybill still can.
            return 'unmatched';
        }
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

    /**
     * Links the confirmation to its payment row (made here if need be), or says why
     * not. Safaricom's delivery lands a KP<id> payment on its prompt inside the
     * prompt's window or when it is the prompt's receipt; support (forRider) on any
     * payment that could be its own.
     */
    private function link(object $row, ?BodaRider $forRider, bool $asNew = false): ?string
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

        return DB::transaction(function () use ($row, $rider, $prompt, $asNew): ?string {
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
                if ($p->mpesa_receipt !== null && $p->mpesa_receipt !== $transId) {
                    if (! self::isBooking($fresh) && $this->bookedOnly($p->mpesa_receipt)) {
                        // Safaricom names another transaction than the one support booked onto it: that may be typed wrong.
                        $this->markKept($fresh, self::BOOKED_TWIN);
                        $this->alertBookedTwin($fresh, (string) $p->mpesa_receipt, $p, true);

                        return 'unmatched';
                    }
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
                    // Settled on stkQuery alone, it takes this as its receipt and is not credited again. Were it
                    // a second payment, the prompt's own transaction still reaches us (Pull) as second_payment.
                    $p->forceFill(['mpesa_receipt' => $transId, 'paid_at' => $p->paid_at ?? $fresh->paid_at])->save();
                    if ($p->ledger_id !== null) {
                        DB::afterCommit(fn () => $this->announce($p->refresh()));
                    }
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
                } elseif (! $asNew && ! self::isBooking($fresh) && ($twin = $this->bookedTwin($fresh, $rider)) !== null) {
                    // Safaricom's copy of what support may have booked under a mistyped TransID: held, never credited twice.
                    $this->markKept($fresh, self::BOOKED_TWIN);
                    $this->alertBookedTwin($fresh, (string) $twin->mpesa_receipt, $twin, false);

                    return 'unmatched';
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

        return self::inWindow($p, Carbon::parse((string) $row->paid_at, 'UTC')) ? $p : null;
    }

    /** Whether $paidAt falls while the prompt was on the phone, with clock slack either side. */
    private static function inWindow(BodaCommissionPayment $p, Carbon $paidAt): bool
    {
        $slack = self::PROMPT_WINDOW_SLACK_MINUTES;

        return $paidAt->betweenIncluded($p->created_at->copy()->subMinutes($slack), $p->created_at->copy()->addSeconds(self::promptSeconds())->addMinutes($slack));
    }

    /**
     * Whether a KP<id> row must not be booked apart from a prompt: as new while
     * its own prompt's transaction is unknown, only support-booked, or is this
     * one; or, landing on no prompt (as new, or not its amount), while any prompt
     * it could belong to is unknown (an amount or id typed wrong), whatever the
     * amount; or, typed by support and crediting its prompt, while another is
     * unknown: any, if paid outside that prompt's window; one of that amount
     * whose window holds the time, if inside (a sibling retried minutes apart).
     * The prompts in the way are left in blocking().
     */
    private function kpRefused(object $row, string $brand, BodaRider $rider, bool $asNew): bool
    {
        $this->blocking = [];
        $typed = self::isBooking($row);
        $own = $this->ownPrompt($row, $brand);
        if ($own !== null && $own->failure === self::DUPLICATE) {
            $asNew = $asNew || (int) $own->rider_id === (int) $rider->id;
            $own = null;
        }
        if ($asNew && $own !== null && ($own->ledger_id === null || $own->mpesa_receipt === null || $own->mpesa_receipt === (string) $row->trans_id
            || $this->bookedOnly($own->mpesa_receipt))) {
            $this->blocking = [(int) $own->id];

            return true;
        }
        if ($typed && ! $asNew && $own !== null && $own->ledger_id === null) {
            // Support typed it and it credits its prompt: it may be a sibling's (id typed wrong) while that one is unknown.
            $others = array_values(array_diff($this->unknownPrompts($row, $brand, (int) $rider->id), [(int) $own->id]));
            if ($others !== [] && $this->promptFor($row) !== null) {
                $paidAt = Carbon::parse((string) $row->paid_at, 'UTC');
                $others = BodaCommissionPayment::whereKey($others)->where('amount_cents', (int) $row->amount_cents)->orderBy('id')->get()
                    ->filter(fn (BodaCommissionPayment $p): bool => self::inWindow($p, $paidAt))->map(fn ($p): int => (int) $p->id)->values()->all();
            }
            $this->blocking = $others;

            return $others !== [];
        }
        if ($asNew || $own === null) {
            $this->blocking = $this->unknownPrompts($row, $brand, (int) $rider->id);
        }

        return $this->blocking !== [];
    }

    /**
     * The prompts that stopped the last refused KP<id> booking or match
     * (prompt_receipt_unknown): their own transaction must be found or closed first.
     *
     * @return list<int>
     */
    public function blocking(): array
    {
        return $this->blocking;
    }

    /**
     * For a KP<id> row: prompts of the rider credited or the one the id names whose
     * own transaction is unknown: settled without a receipt, or open with no final
     * answer. On Safaricom's copy only those on its shortcode; on support's typed
     * one any (its shortcode is no more trusted than its amount). Empty for any other account.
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
            ->when(! self::isBooking($row), fn (Builder $q) => $q->whereRaw("ltrim(coalesce(short_code, ''), '0') = ?", [ltrim(trim((string) $row->short_code), '0')]))
            ->whereNull('mpesa_receipt')
            ->where(fn (Builder $q) => $q->whereNotNull('ledger_id')
                ->orWhere(fn (Builder $q) => $q->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->whereNull('answered_at')))
            ->orderBy('id')->pluck('id')->map(fn ($v): int => (int) $v)->all();
    }

    /**
     * Support's message for a refused KP<id> booking.
     *
     * @param  list<int>  $ids
     */
    public static function blockedMessage(array $ids): string
    {
        $codes = BodaCommissionPayment::whereKey($ids)->pluck('short_code', 'id');
        $named = implode(', ', array_map(fn (int $id): string => "{$id} on ".($codes[$id] ?? '?'), $ids));

        return 'prompt_receipt_unknown: prompt(s) '.($ids === [] ? '?' : $named).' have no known transaction, so this may be one of theirs. '
            .'Find the KP<id> payment of each on the statement and book it (it lands on its prompt), or close one not there with boda:settle-payment <id> --unpaid --statement-checked; then retry.';
    }

    /**
     * Payments of the rider of that amount whose time (or, without one, the prompt's)
     * is within TWIN_MINUTES of $paidAt and whose transaction a support booking of it
     * would credit again: credited on a receipt more than a booking vouches for (a
     * booking-only one is bookedTwin's), or a prompt whose own transaction is unknown
     * (settled without a receipt, or open with no final answer). Any shortcode: the
     * typed one is no more trusted than the TransID. As "id (receipt)", for support.
     *
     * @return list<string>
     */
    private function possibleDuplicates(BodaRider $rider, int $cents, Carbon $paidAt): array
    {
        $window = [$paidAt->copy()->utc()->subMinutes(self::TWIN_MINUTES), $paidAt->copy()->utc()->addMinutes(self::TWIN_MINUTES)];

        return BodaCommissionPayment::where('brand', (string) $rider->brand)->where('rider_id', $rider->id)->where('amount_cents', $cents)
            ->whereRaw('coalesce(paid_at, created_at) between ? and ?', $window)
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNotNull('ledger_id')->whereNotNull('mpesa_receipt')->whereNotIn('mpesa_receipt', self::bookingOnlyIds()))
                ->orWhere(fn (Builder $q) => $q->where('via', BodaCommissionPayment::STK)->whereNull('mpesa_receipt')->where(fn (Builder $q) => $q->whereNotNull('ledger_id')
                    ->orWhere(fn (Builder $q) => $q->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->whereNull('answered_at')))))
            ->orderBy('id')->get()->map(fn (BodaCommissionPayment $p): string => $p->id.' ('.($p->mpesa_receipt ?? 'no receipt').')')->all();
    }

    /** The payments that stopped the last booking as possible_duplicate. @return list<string> */
    public function duplicates(): array
    {
        return $this->duplicates;
    }

    /** TransIDs only a support booking vouches for: no Safaricom copy of them seen since. */
    public static function bookingOnlyIds(): \Illuminate\Database\Query\Builder
    {
        return DB::table('boda_paybill_confirmations')->select('trans_id')->whereNull('safaricom_at')->whereRaw("payload->>'Source' = 'support'");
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

    /**
     * A credited payment of the rider, same shortcode and amount, paid near this
     * row's time (or, untimed, within Pull's 48h), whose receipt only support
     * vouches for: this row may be the real one of a mistyped booking.
     */
    private function bookedTwin(object $row, BodaRider $rider): ?BodaCommissionPayment
    {
        $paidAt = $row->paid_at !== null ? Carbon::parse((string) $row->paid_at, 'UTC') : null;

        return BodaCommissionPayment::where('brand', (string) $rider->brand)->where('rider_id', $rider->id)->where('amount_cents', (int) $row->amount_cents)
            ->whereNotNull('ledger_id')->whereRaw("ltrim(coalesce(short_code, ''), '0') = ?", [ltrim(trim((string) $row->short_code), '0')])
            ->whereIn('mpesa_receipt', self::bookingOnlyIds())
            ->when($paidAt !== null,
                fn (Builder $q) => $q->whereBetween('paid_at', [$paidAt->copy()->subMinutes(self::TWIN_MINUTES), $paidAt->copy()->addMinutes(self::TWIN_MINUTES)]),
                fn (Builder $q) => $q->where('paid_at', '>=', now()->subHours(48)))
            ->orderBy('id')->first();
    }

    /** Safaricom's $row and a booking support typed as $booked (on $payment, never confirmed): one may be the other. Sent after commit. */
    private function alertBookedTwin(object $row, string $booked, BodaCommissionPayment $payment, bool $prompt): void
    {
        $transId = (string) $row->trans_id;
        $amount = CommissionPolicy::kes((int) $row->amount_cents);
        Log::error('boda paybill: Safaricom\'s copy may be a support booking typed wrong', ['trans_id' => $transId, 'booked' => $booked, 'payment_id' => $payment->id]);
        $this->alert(new PlatformEvent(
            event: 'boda.paybill.booked_mismatch',
            severity: 'critical',
            class: 'alert',
            title: 'Boda fee payment booked wrong',
            summary: "M-Pesa {$transId} (KES {$amount}) from Safaricom, ".($prompt ? "prompt {$payment->id}'s own" : "rider {$payment->rider_id}'s")
                .", kept: payment {$payment->id} holds {$booked}, booked by support, never confirmed. {$booked} not on the statement: typed wrong, "
                ."{$payment->id} took this money, boda:dismiss-paybill {$transId}".($prompt ? '.' : "; both there: boda:match-paybill {$transId} {$payment->rider_id} --as-new."),
            brand: (string) $payment->brand,
            subject: ['type' => 'boda_paybill', 'id' => $transId],
            data: ['trans_id' => $transId, 'booked' => $booked, 'payment_id' => (int) $payment->id],
            dedupeKey: 'boda.paybill.booked_mismatch:'.$booked.':'.$transId,
            windowMinutes: 1440,
        ));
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
            summary: "M-Pesa {$transId} (KES {$amount}) was kept, not credited: {$reason}. ".($reason === self::BOOKED_TWIN
                ? 'It may be one support booked under a mistyped TransID (booked_mismatch): check the statement; typed wrong, boda:dismiss-paybill; both real, boda:match-paybill --as-new.'
                : 'Check the statement, then boda:match-paybill.'),
            brand: $brand !== '' ? $brand : null,
            subject: ['type' => 'boda_paybill', 'id' => $transId],
            data: ['trans_id' => $transId, 'reason' => $reason, 'amount' => $amount],
            dedupeKey: 'boda.paybill.kept:'.$transId,
            windowMinutes: 1440,
        ));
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
            if ($this->client((string) $rider->brand) === null || ! self::pullRegistered((string) $rider->brand, $this->shortCode((string) $rider->brand))
                || self::sharedShortCodes((string) $rider->brand) !== []) {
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
        // The receipt held was booked by support and never confirmed: Safaricom's own may show it typed wrong.
        $twin = $this->bookedOnly($payment->mpesa_receipt);
        if ($twin) {
            $this->alertBookedTwin((object) ['trans_id' => $transId, 'amount_cents' => (int) $payment->amount_cents], (string) $payment->mpesa_receipt, $payment, true);
        }
        if (BodaCommissionPayment::where('mpesa_receipt', $transId)->exists()) {
            return;
        }
        $row = [
            'brand' => (string) $payment->brand, 'reason' => $twin ? self::BOOKED_TWIN : 'second_payment', 'trans_id' => $transId, 'account' => self::promptAccount($payment),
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
                // Safaricom's time only (Pull's backstop reads it); completed_at says when it settled.
                'paid_at' => $fresh->paid_at ?? $paidAt,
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
                    'push answer lost, no callback can name it. '.($pulled ? 'The hourly Pull finds it if paid (48h).' : "Pull does not cover shortcode {$code}.")
                    .' Statement: found, boda:book-paybill (kept: match-paybill); absent, boda:settle-payment '.$p->id.' --unpaid --statement-checked.',
                    ['kept_trans_ids' => $kept->pluck('trans_id')->values()->all(), 'short_code' => $code]);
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
                    "M-Pesa called back paid ({$p->mpesa_receipt}) but stkQuery never confirmed it in ".self::lookbackHours().'h; still asked hourly. '
                    ."Check the statement: if {$p->mpesa_receipt} is there, boda:book-paybill (or boda:settle-payment {$p->id}); if not, leave it.",
                    ['receipt' => $p->mpesa_receipt]);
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
                    'M-Pesa refused this prompt and it is closed past the '.self::lookbackHours().'h lookback. If the statement shows it paid: boda:settle-payment, or boda:book-paybill.', []);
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

    /** @param  list<int>  $ids  newly marked unanswered */
    private function alertUnanswered(string $brand, array $ids): void
    {
        $open = BodaCommissionPayment::where('brand', $brand)->where('failure', self::UNANSWERED)->whereNull('ledger_id')
            ->whereIn('status', [BodaCommissionPayment::PENDING, BodaCommissionPayment::TIMED_OUT])->count();
        $this->alert(new PlatformEvent(
            event: 'boda.payment.unanswered',
            severity: 'high',
            class: 'alert',
            title: 'Boda fee prompts never answered',
            summary: count($ids)." {$brand} fee prompt(s) without a final stkQuery answer in ".self::lookbackHours()."h ({$open} open, e.g. {$ids[0]}), left open. "
                .'Each: boda:settle-payment <id> asks again; paid on the statement (KP<id>): boda:book-paybill; not there: boda:settle-payment <id> --unpaid --statement-checked.',
            brand: $brand,
            subject: ['type' => 'boda_commission_payment', 'id' => 'unanswered'],
            data: ['payment_ids' => array_slice($ids, 0, 50), 'open' => $open],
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
