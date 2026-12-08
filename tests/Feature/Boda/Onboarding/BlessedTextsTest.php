<?php

declare(strict_types=1);

namespace Tests\Feature\Boda\Onboarding;

use App\Services\Sms\BlessedTexts;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** BlessedTexts: success is 2xx AND the first item's status_code 1000. One request, never retried. */
final class BlessedTextsTest extends TestCase
{
    private const URL = 'https://api.blessedtexts.com/api/sms/v1/sendsms';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.blessedtexts.key' => 'k-secret', 'services.blessedtexts.sender_id' => 'KOMIUT']);
        BlessedTexts::resetWarning();
    }

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function bodies(): array
    {
        return [
            'string code' => [[['status_code' => '1000', 'status_desc' => 'Success']], '1000'],
            'int code' => [[['status_code' => 1000]], '1000'],
            'low credit' => [[['status_code' => '1009']], '1009'],
            'first item wins' => [[['status_code' => '1001'], ['status_code' => '1000']], '1001'],
            'empty list' => [[], null],
            'object not list' => [['status_code' => '1000'], null],
            'item not array' => [['1000'], null],
            'no code' => [[['status_desc' => 'x']], null],
            'scalar' => ['1000', null],
            'null' => [null, null],
        ];
    }

    #[Test]
    #[DataProvider('bodies')]
    public function the_status_code_is_read_from_the_first_item_only(mixed $body, ?string $expected): void
    {
        $this->assertSame($expected, BlessedTexts::statusCode($body));
    }

    #[Test]
    public function a_1000_on_a_2xx_is_sent_as_one_json_post(): void
    {
        Http::fake([self::URL => Http::response([['status_code' => '1000']], 200)]);

        $this->assertTrue(app(BlessedTexts::class)->send('254712345678', 'hello'));

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'POST'
            && $r->isJson()
            && $r->data() === ['api_key' => 'k-secret', 'sender_id' => 'KOMIUT', 'message' => 'hello', 'phone' => '254712345678']);
    }

    #[Test]
    public function anything_else_is_not_sent_and_never_retried(): void
    {
        $cases = [
            [[['status_code' => '1001']], 200],
            [[['status_code' => '1000']], 500],
            [[['status_code' => '1000']], 401],
            ['not json', 200],
            [[], 200],
        ];
        $current = null;
        Http::fake([self::URL => function () use (&$current) {
            return Http::response($current[0], $current[1]);
        }]);
        foreach ($cases as $i => $case) {
            $current = $case;
            $this->assertFalse(app(BlessedTexts::class)->send('254712345678', 'x'), json_encode($case));
            Http::assertSentCount($i + 1);
        }
    }

    #[Test]
    public function a_connection_failure_is_false_and_logs_no_detail(): void
    {
        Log::spy();
        Http::fake([self::URL => fn () => throw new ConnectionException('cURL error: secret body 123456')]);

        $this->assertFalse(app(BlessedTexts::class)->send('254712345678', '123456 is your code'));

        Http::assertSentCount(0);
        Log::shouldHaveReceived('warning')->with('blessedtexts: request failed', ['phone' => '2547****678', 'exception' => ConnectionException::class])->once();
    }

    #[Test]
    public function low_credit_is_critical(): void
    {
        Log::spy();
        Http::fake([self::URL => Http::response([['status_code' => '1009']], 200)]);

        $this->assertFalse(app(BlessedTexts::class)->send('254712345678', 'x'));

        Log::shouldHaveReceived('critical')->with('blessedtexts: low credit')->once();
    }

    #[Test]
    public function unconfigured_sends_nothing_and_warns_once(): void
    {
        Log::spy();
        Http::fake();
        config(['services.blessedtexts.sender_id' => '']);

        $this->assertFalse(app(BlessedTexts::class)->send('254712345678', 'x'));
        $this->assertFalse(app(BlessedTexts::class)->send('254712345678', 'x'));

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->with('blessedtexts: not configured')->once();
    }

    #[Test]
    public function the_key_and_sender_have_no_defaults(): void
    {
        $config = require base_path('config/services.php');
        $this->assertArrayHasKey('blessedtexts', $config);
        $this->assertSame(10, $config['blessedtexts']['timeout']);
        $this->assertSame(self::URL, $config['blessedtexts']['url']);
    }

    #[Test]
    public function send_many_reports_each_number_by_its_key(): void
    {
        Log::spy();
        Http::fake([self::URL => function (HttpRequest $r) {
            return match ($r->data()['phone']) {
                '254711000001' => Http::response([['status_code' => '1000']], 200),
                '254711000002' => Http::response([['status_code' => '1009']], 200),
                default => Http::failedConnection('cURL error: secret body'),
            };
        }]);

        $out = app(BlessedTexts::class)->sendMany([7 => '254711000001', 9 => '254711000002', 11 => '254711000003', 12 => null], 'hi', 2.5);

        $this->assertSame([7 => true, 9 => false, 11 => false, 12 => false], $out);
        Http::assertSent(fn (HttpRequest $r): bool => $r->data() === ['api_key' => 'k-secret', 'sender_id' => 'KOMIUT', 'message' => 'hi', 'phone' => '254711000001']);
        Log::shouldHaveReceived('critical')->with('blessedtexts: low credit')->once();
        Log::shouldHaveReceived('warning')->with('blessedtexts: not sent', ['phone' => '2547****002', 'http' => 200, 'status_code' => '1009'])->once();
        Log::shouldHaveReceived('warning')->with('blessedtexts: request failed', ['phone' => '2547****003', 'exception' => ConnectionException::class])->once();
    }

    #[Test]
    public function send_many_unconfigured_sends_nothing(): void
    {
        Http::fake();
        config(['services.blessedtexts.key' => '']);

        $this->assertSame(['a' => false], app(BlessedTexts::class)->sendMany(['a' => '254711000001'], 'x'));
        Http::assertNothingSent();
    }
}
