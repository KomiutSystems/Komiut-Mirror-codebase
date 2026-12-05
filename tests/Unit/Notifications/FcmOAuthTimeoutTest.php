<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Services\Notifications\FcmSender;
use Google\Client as GoogleClient;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FcmOAuthTimeoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['cache.default' => 'array']);
    }

    #[Test]
    #[DataProvider('timeouts')]
    public function the_real_sdk_sends_its_signed_assertion_through_the_bounded_client(int $timeout): void
    {
        $sender = new class extends FcmSender
        {
            public array $history = [];

            public ?GoogleClient $sdk = null;

            public function token(array $credentials, int $timeout): ?string
            {
                return $this->typedAccessToken($credentials, $timeout);
            }

            protected function typedGoogleClient(): GoogleClient
            {
                return $this->sdk = new class extends GoogleClient
                {
                    public ?ClientInterface $assertionHttp = null;

                    public function fetchAccessTokenWithAssertion(?ClientInterface $authHttp = null)
                    {
                        // Fail closed before the SDK can create an uncontrolled default HTTP client.
                        if ($authHttp === null) {
                            throw new LogicException('An explicit OAuth HTTP client is required by this test.');
                        }
                        $this->assertionHttp = $authHttp;

                        return parent::fetchAccessTokenWithAssertion($authHttp);
                    }
                };
            }

            protected function typedAuthHttpClient(int $timeout): ClientInterface
            {
                $options = parent::typedAuthHttpClient($timeout)->getConfig();
                $stack = HandlerStack::create(new MockHandler([
                    new Response(200, ['Content-Type' => 'application/json'], json_encode([
                        'access_token' => 'offline-sdk-token', 'token_type' => 'Bearer', 'expires_in' => 3600,
                    ], JSON_THROW_ON_ERROR)),
                ]));
                $stack->push(Middleware::history($this->history));

                return new Client(array_replace($options, ['handler' => $stack]));
            }
        };
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privateKey));
        $credentials = [
            'type' => 'service_account', 'project_id' => 'offline-test',
            'private_key_id' => bin2hex(random_bytes(16)), 'private_key' => $privateKey,
            'client_email' => 'offline-test@offline-test.iam.gserviceaccount.com',
            'client_id' => '1', 'token_uri' => 'https://oauth2.googleapis.com/token',
        ];

        $this->assertSame('offline-sdk-token', $sender->token($credentials, $timeout));
        $this->assertInstanceOf(ClientInterface::class, $sender->sdk->assertionHttp);
        $this->assertCount(1, $sender->history);
        $exchange = $sender->history[0];
        $this->assertSame($timeout, $exchange['options']['timeout']);
        $this->assertSame(1, $exchange['options']['connect_timeout']);
        $this->assertSame('POST', $exchange['request']->getMethod());
        $this->assertSame('https://oauth2.googleapis.com/token', (string) $exchange['request']->getUri());
        parse_str((string) $exchange['request']->getBody(), $body);
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $body['grant_type']);
        $segments = explode('.', $body['assertion']);
        $this->assertCount(3, $segments);
        $details = openssl_pkey_get_details($key);
        $signature = base64_decode(strtr($segments[2], '-_', '+/'), true);
        $this->assertNotFalse($signature);
        $this->assertSame(1, openssl_verify($segments[0].'.'.$segments[1], $signature, $details['key'], OPENSSL_ALGO_SHA256));

        $this->assertSame('offline-sdk-token', $sender->token($credentials, $timeout));
        $this->assertCount(1, $sender->history, 'The existing OAuth cache must still avoid a second exchange.');
        Http::assertNothingSent();
    }

    public static function timeouts(): array
    {
        return ['one remaining second' => [1], 'normal typed budget' => [2]];
    }

    #[Test]
    public function the_sdk_refresh_alias_does_not_forward_its_configured_http_client(): void
    {
        // Stop at the real alias's delegate: demonstrating the old bug must never open a socket.
        $sdk = new class extends GoogleClient
        {
            public ?ClientInterface $assertionHttp = null;

            public function fetchAccessTokenWithAssertion(?ClientInterface $authHttp = null)
            {
                $this->assertionHttp = $authHttp;

                return [];
            }
        };
        $bounded = new Client(['handler' => new MockHandler, 'timeout' => 2, 'connect_timeout' => 1]);
        $sdk->setHttpClient($bounded);

        $sdk->refreshTokenWithAssertion();

        $this->assertSame($bounded, $sdk->getHttpClient());
        $this->assertNull($sdk->assertionHttp, 'The assertion refresh alias does not use the configured client.');
        $sdk->fetchAccessTokenWithAssertion($bounded);
        $this->assertSame($bounded, $sdk->assertionHttp);
    }
}
