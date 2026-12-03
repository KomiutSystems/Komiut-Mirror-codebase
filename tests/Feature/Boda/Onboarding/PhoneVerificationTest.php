<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Models\Boda\BodaOtpChallenge;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\Hmac;
use App\Services\Boda\Onboarding\OnboardingResult;
use App\Services\Boda\Onboarding\PhoneVerification;
use App\Services\Sms\BlessedTexts;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Queues\QueueTestCase;

/** Boda phone OTP: limits (in the DB), HMAC-only storage, attempts, expiry, single use, no enumeration, no secrets in logs. */
final class PhoneVerificationTest extends QueueTestCase
{
    private const URL = 'https://api.blessedtexts.com/api/sms/v1/sendsms';

    private const PHONE = '0712345678';

    private const MSISDN = '254712345678';

    protected function setUp(): void
    {
        parent::setUp();
        Context::add('brand', 'testing');
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        config(['services.blessedtexts.key' => 'test-key-abc', 'services.blessedtexts.sender_id' => 'KOMIUT']);
        BlessedTexts::resetWarning();
        Http::fake([self::URL => fn () => Http::response([['status_code' => $this->gatewayCode, 'status_desc' => 'x', 'message_id' => 1, 'mobile_number' => self::MSISDN]], $this->gatewayHttp)]);
    }

    private string $gatewayCode = '1000';

    private int $gatewayHttp = 200;

    private function fakeGateway(string $statusCode, int $http = 200): void
    {
        $this->gatewayCode = $statusCode;
        $this->gatewayHttp = $http;
    }

    private function otp(): PhoneVerification
    {
        return app(PhoneVerification::class);
    }

    private function send(string $phone = self::PHONE, ?string $ip = '10.0.0.1', ?string $device = null): OnboardingResult
    {
        return $this->otp()->send('testing', $phone, $ip, $device);
    }

    /** The code out of the last SMS the gateway was asked to send. */
    private function lastCode(): string
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded, 'no SMS was sent');
        [$request] = $recorded->last();
        $this->assertSame(1, preg_match('/^(\d{6}) is your /', (string) $request['message'], $m));

        return $m[1];
    }

    private function assertTooMany(OnboardingResult $r, ?int $retryAfter = null): void
    {
        $this->assertSame(429, $r->status);
        $this->assertSame('too_many_requests', $r->reason());
        $header = $r->toResponse()->headers->get('Retry-After');
        $this->assertNotNull($header);
        $this->assertGreaterThanOrEqual(1, (int) $header);
        if ($retryAfter !== null) {
            $this->assertSame($retryAfter, (int) $header);
        }
    }

    // ---- send ----

    #[Test]
    public function a_code_is_texted_and_only_its_hmac_is_stored(): void
    {
        $r = $this->send();

        $this->assertTrue($r->ok);
        $this->assertSame(202, $r->status);
        $this->assertSame(['sent' => true, 'resend_after' => 30, 'expires_in' => 300], $r->body);

        $code = $this->lastCode();
        Http::assertSent(fn (HttpRequest $req): bool => $req->url() === self::URL
            && $req['api_key'] === 'test-key-abc'
            && $req['sender_id'] === 'KOMIUT'
            && $req['phone'] === self::MSISDN
            && $req['message'] === "{$code} is your Testing verification code. It expires in 5 minutes. Do not share it.");

        $row = (array) DB::table('boda_otp_challenges')->first();
        $this->assertSame(self::MSISDN, $row['phone']);
        $this->assertSame('testing', $row['brand']);
        $this->assertSame(Hmac::otp(self::MSISDN, $code), $row['code_hmac']);
        $this->assertSame(hash_hmac('sha256', self::MSISDN.'|'.$code, (string) config('app.key')), $row['code_hmac']);
        foreach ($row as $column => $value) {
            if ($column !== 'code_hmac') {
                $this->assertStringNotContainsString($code, (string) $value, "the code leaked into {$column}");
            }
        }
        $this->assertSame('10.0.0.1', $row['ip']);
    }

    #[Test]
    public function a_phone_that_is_not_a_kenyan_mobile_is_a_validation_error(): void
    {
        foreach (['', '12345', '+255712345678', '0812345678', 'not-a-phone'] as $bad) {
            $r = $this->send($bad);
            $this->assertSame(400, $r->status, $bad);
            $this->assertArrayHasKey('phone', $r->body['errors']);
        }
        Http::assertNothingSent();
        $this->assertSame(0, BodaOtpChallenge::count());
    }

    #[Test]
    public function every_shape_of_one_number_is_one_phone(): void
    {
        $this->assertTrue($this->send('+254 712 345 678')->ok);
        $this->assertTooMany($this->send('712345678'));
        $this->assertSame(1, BodaOtpChallenge::where('phone', self::MSISDN)->count());
    }

    #[Test]
    public function the_answer_is_identical_for_known_and_unknown_phones(): void
    {
        $known = $this->makeUser();
        $known->forceFill(['phone' => '0711111111'])->save();
        app(Applications::class)->firstOrCreate('testing', '0711111111');

        $a = $this->send('0711111111', '10.0.0.1');
        $b = $this->send('0722222222', '10.0.0.2');

        $this->assertSame($a->status, $b->status);
        $this->assertSame($a->body, $b->body);
        $this->assertSame($a->toResponse()->headers->all('content-type'), $b->toResponse()->headers->all('content-type'));
    }

    #[Test]
    public function a_new_code_consumes_the_earlier_open_one(): void
    {
        $this->send();
        $first = $this->lastCode();
        $this->travel(31)->seconds();
        $this->send();
        $second = $this->lastCode();

        $this->assertSame(1, BodaOtpChallenge::whereNull('consumed_at')->count());
        if ($first !== $second) {
            $this->assertSame('otp_invalid', $this->otp()->verify('testing', self::PHONE, $first)->reason());
        }
        $this->assertTrue($this->otp()->verify('testing', self::PHONE, $second)->ok);
    }

    // ---- limits ----

    #[Test]
    public function a_resend_inside_the_cooldown_is_refused_with_the_seconds_left(): void
    {
        $this->assertTrue($this->send()->ok);
        $this->assertTooMany($this->send(), 30);

        $this->travel(10)->seconds();
        $this->assertTooMany($this->send(), 20);

        $this->travel(20)->seconds();
        $this->assertTrue($this->send()->ok);
    }

    #[Test]
    public function a_phone_gets_three_codes_per_fifteen_minutes(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->send()->ok, "send {$i}");
            $this->travel(31)->seconds();
        }

        // The first left 93s ago; it leaves the window in 900 - 93.
        $this->assertTooMany($this->send(), 807);

        $this->travel(807)->seconds();
        $this->assertTrue($this->send()->ok);
    }

    #[Test]
    public function a_phone_gets_ten_codes_per_day(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($this->send()->ok, "send {$i}");
            $this->travel(301)->seconds();
        }

        $this->assertTooMany($this->send(), 86400 - 10 * 301);
    }

    #[Test]
    public function an_ip_gets_twenty_codes_per_hour(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->send('07100000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), '41.90.1.1')->ok, "send {$i}");
        }

        $this->assertTooMany($this->send('0719999999', '41.90.1.1'), 3600);
        $this->assertTrue($this->send('0719999999', '41.90.1.2')->ok);
    }

    #[Test]
    public function a_device_gets_six_codes_per_hour(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->assertTrue($this->send('071000000'.$i, '10.1.0.'.$i, 'device-1')->ok, "send {$i}");
        }

        $this->assertTooMany($this->send('0719999999', '10.2.0.1', 'device-1'), 3600);
        $this->assertTrue($this->send('0719999999', '10.2.0.1', 'device-2')->ok);
    }

    #[Test]
    public function the_global_circuit_breaker_stops_sms_pumping(): void
    {
        config(['boda.onboarding.sends_global_hour' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->send('071000000'.$i, '10.1.0.'.$i)->ok);
        }
        $this->travel(100)->seconds();

        $this->assertTooMany($this->send('0719999999', '10.9.9.9'), 3500);
        $this->assertCount(3, Http::recorded());
    }

    // ---- verify ----

    #[Test]
    public function the_right_code_verifies_once(): void
    {
        $this->send();
        $code = $this->lastCode();

        $r = $this->otp()->verify('testing', '+254712345678', $code);
        $this->assertTrue($r->ok);
        $this->assertSame(self::MSISDN, $r->phone);
        $this->assertNotNull(BodaOtpChallenge::first()->consumed_at);

        // Single use.
        $this->assertSame('otp_expired', $this->otp()->verify('testing', self::PHONE, $code)->reason());
    }

    #[Test]
    public function consuming_a_challenge_succeeds_for_exactly_one_caller(): void
    {
        $this->send();
        $id = (int) BodaOtpChallenge::firstOrFail()->id;

        $this->assertTrue($this->otp()->consume($id));
        $this->assertFalse($this->otp()->consume($id));
    }

    #[Test]
    public function a_wrong_code_counts_and_five_kill_the_challenge(): void
    {
        $this->send();
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 1; $i <= 5; $i++) {
            $r = $this->otp()->verify('testing', self::PHONE, $wrong);
            $this->assertSame(422, $r->status);
            $this->assertSame(['error' => 'Incorrect code.', 'reason' => 'otp_invalid'], $r->body);
            $this->assertSame($i, (int) BodaOtpChallenge::firstOrFail()->attempts);
        }

        // Dead: even the right code fails now, and attempts stop counting.
        $r = $this->otp()->verify('testing', self::PHONE, $code);
        $this->assertSame(422, $r->status);
        $this->assertSame('otp_invalid', $r->reason());
        $this->assertSame(5, (int) BodaOtpChallenge::firstOrFail()->attempts);
        $this->assertNull(BodaOtpChallenge::firstOrFail()->consumed_at);
    }

    #[Test]
    public function a_code_expires_after_five_minutes(): void
    {
        $this->send();
        $code = $this->lastCode();

        $this->travel(301)->seconds();
        $r = $this->otp()->verify('testing', self::PHONE, $code);
        $this->assertSame(422, $r->status);
        $this->assertSame('otp_expired', $r->reason());
    }

    #[Test]
    public function no_challenge_or_another_brand_is_expired(): void
    {
        $this->assertSame('otp_expired', $this->otp()->verify('testing', self::PHONE, '123456')->reason());

        $this->send();
        $this->assertSame('otp_expired', $this->otp()->verify('safiri', self::PHONE, $this->lastCode())->reason());
    }

    #[Test]
    public function a_malformed_code_is_a_validation_error(): void
    {
        foreach (['', '12345', '1234567', 'abcdef'] as $bad) {
            $r = $this->otp()->verify('testing', self::PHONE, $bad);
            $this->assertSame(400, $r->status);
            $this->assertArrayHasKey('code', $r->body['errors']);
        }
    }

    #[Test]
    public function twenty_wrong_codes_a_day_stop_verifying(): void
    {
        for ($c = 0; $c < 4; $c++) {
            $this->send();
            $code = $this->lastCode();
            $wrong = $code === '000000' ? '111111' : '000000';
            for ($i = 0; $i < 5; $i++) {
                $this->otp()->verify('testing', self::PHONE, $wrong);
            }
            $this->travel(301)->seconds();
        }

        $this->send();
        $code = $this->lastCode();
        $r = $this->otp()->verify('testing', self::PHONE, $code);
        $this->assertTooMany($r, 86400 - 4 * 301);
    }

    /**
     * Runs $call while another connection holds advisory lock $key; with a short
     * lock_timeout here, the call must fail waiting on it (it takes the lock).
     */
    private function assertWaitsOnLock(string $key, callable $call): void
    {
        config(['database.connections.boda_probe' => config('database.connections.'.DB::getDefaultConnection())]);
        $probe = DB::connection('boda_probe');
        $probe->select('SELECT pg_advisory_lock(?)', [crc32($key)]);
        try {
            DB::statement("SET LOCAL lock_timeout = '300ms'");
            try {
                $call();
                $this->fail('did not wait on '.$key);
            } catch (QueryException $e) {
                $this->assertSame('55P03', $e->getCode(), $e->getMessage());
            }
        } finally {
            DB::statement('SET LOCAL lock_timeout = 0');
            $probe->select('SELECT pg_advisory_unlock(?)', [crc32($key)]);
            DB::purge('boda_probe');
        }
    }

    #[Test]
    public function sends_to_different_phones_queue_on_one_global_lock(): void
    {
        // The IP is at its limit: counting before the lock would answer 429 at once.
        for ($i = 0; $i < 20; $i++) {
            BodaOtpChallenge::create(['brand' => 'testing', 'phone' => '25471100'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'code_hmac' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(5), 'ip' => '10.0.0.1']);
        }
        // Shared IP/device/global windows: a different phone must still wait, then count.
        $this->assertWaitsOnLock(PhoneVerification::GLOBAL_LOCK, fn () => $this->send('0799000111'));
        $this->assertSame(20, BodaOtpChallenge::count());
        Http::assertNothingSent();
    }

    #[Test]
    public function verify_counts_the_day_cap_under_the_phone_lock(): void
    {
        // At the day's cap: counting before the lock would answer 429 at once.
        BodaOtpChallenge::create(['brand' => 'testing', 'phone' => self::MSISDN, 'code_hmac' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(5), 'attempts' => 20]);
        $this->assertWaitsOnLock(PhoneVerification::phoneLock(self::MSISDN), fn () => $this->otp()->verify('testing', self::PHONE, '123456'));
    }

    // ---- gateway failures ----

    #[Test]
    public function an_unconfigured_gateway_is_sms_unavailable_and_the_code_is_dead(): void
    {
        config(['services.blessedtexts.key' => null]);

        $r = $this->send();

        $this->assertSame(503, $r->status);
        $this->assertSame('sms_unavailable', $r->reason());
        Http::assertNothingSent();
        $this->assertNotNull(BodaOtpChallenge::firstOrFail()->consumed_at);
    }

    #[Test]
    public function low_credit_is_sms_unavailable_and_raised_as_critical(): void
    {
        $this->fakeGateway('1009');
        Log::spy();

        $r = $this->send();

        $this->assertSame(503, $r->status);
        $this->assertSame('sms_unavailable', $r->reason());
        $this->assertNotNull(BodaOtpChallenge::firstOrFail()->consumed_at);
        Log::shouldHaveReceived('critical')->with('blessedtexts: low credit')->once();
    }

    #[Test]
    public function nothing_secret_is_ever_logged(): void
    {
        Log::spy();

        // A failed send, an unconfigured send and a verify all log something or nothing; never a secret.
        $this->fakeGateway('1001', 500);
        $this->send();
        [$failed] = Http::recorded()->last();
        $failedMessage = (string) $failed['message'];
        $failedCode = substr($failedMessage, 0, 6);

        $this->travel(31)->seconds();
        $this->fakeGateway('1000');
        $this->send();
        $code = $this->lastCode();
        $this->otp()->verify('testing', self::PHONE, $code === '000000' ? '111111' : '000000');
        $this->otp()->verify('testing', self::PHONE, $code);

        config(['services.blessedtexts.key' => null]);
        $this->travel(31)->seconds();
        $this->send();

        $secrets = [$code, $failedCode, $failedMessage, 'test-key-abc', self::MSISDN, self::PHONE];
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log'] as $level) {
            Log::shouldNotHaveReceived($level, function (...$args) use ($secrets): bool {
                $flat = json_encode($args);
                foreach ($secrets as $s) {
                    if (str_contains((string) $flat, $s)) {
                        return true;
                    }
                }

                return false;
            });
        }
        // The failures were logged, masked.
        Log::shouldHaveReceived('warning')->with('blessedtexts: not sent', \Mockery::on(fn ($ctx): bool => ($ctx['phone'] ?? null) === '2547****678'));
        Log::shouldHaveReceived('warning')->with('blessedtexts: not configured');
    }
}
