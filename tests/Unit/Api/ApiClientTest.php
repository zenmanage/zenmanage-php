<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\NullLogger;
use Zenmanage\Api\ApiClient;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Exception\InvalidRulesException;
use Zenmanage\Flags\Context\Context;

final class ApiClientTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function makeClient(Mockery\MockInterface $httpClient): ApiClient
    {
        /** @var \GuzzleHttp\Client&Mockery\MockInterface $httpClientTyped */
        $httpClientTyped = $httpClient;

        return new ApiClient(
            environmentToken: 'env-token',
            apiEndpoint: 'https://api.example.com',
            logger: new NullLogger(),
            httpClient: $httpClientTyped,
        );
    }

    private function rulesFixture(): string
    {
        $contents = file_get_contents(__DIR__ . '/../../Fixtures/rules.json');

        return is_string($contents) ? $contents : '';
    }

    private function guzzleException(string $message): GuzzleException
    {
        return new class ($message) extends \Exception implements GuzzleException {
            public function __construct(string $message)
            {
                parent::__construct($message);
            }
        };
    }

    public function testGetRulesReturnsParsedResponse(): void
    {
        $httpClient = Mockery::mock(Client::class);

        $metadata = new Response(200, [], json_encode([
            'data' => [
                'cdn' => 'https://cdn.example.com',
                'path' => '/rules.json',
            ],
        ]) ?: '');

        $rules = new Response(200, [], $this->rulesFixture());

        /** @var \Mockery\Expectation $getMetadata */
        $getMetadata = $httpClient->shouldReceive('get');
        $getMetadata->once()->with('v1/flag-json', Mockery::any())->andReturn($metadata);

        /** @var \Mockery\Expectation $getRules */
        $getRules = $httpClient->shouldReceive('get');
        $getRules->once()->with('https://cdn.example.com/rules.json')->andReturn($rules);

        $client = $this->makeClient($httpClient);
        $response = $client->getRules();

        $this->assertSame('2026-01-15', $response->getVersion());
        $this->assertNotNull($response->getFlagByKey('test-feature'));
    }

    public function testGetRulesThrowsWhenMetadataInvalid(): void
    {
        $httpClient = Mockery::mock(Client::class);
        /** @var \Mockery\Expectation $get */
        $get = $httpClient->shouldReceive('get');
        $get->once()->with('v1/flag-json', Mockery::any())->andReturn(new Response(200, [], 'not-json'));

        $client = $this->makeClient($httpClient);

        $this->expectException(InvalidRulesException::class);
        $client->getRules();
    }

    public function testGetRulesRetriesAndThrowsWhenAllAttemptsFail(): void
    {
        $httpClient = Mockery::mock(Client::class);
        $exception = $this->guzzleException('network down');

        /** @var \Mockery\Expectation $get */
        $get = $httpClient->shouldReceive('get');
        $get->times(3)->with('v1/flag-json', Mockery::any())->andThrow($exception);

        $client = $this->makeClient($httpClient);

        $this->expectException(FetchRulesException::class);
        $client->getRules();
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function rulesStatuses(): array
    {
        return [
            'status 401' => [401, 1],
            'status 403' => [403, 1],
            'status 404' => [404, 1],
            'status 408' => [408, 3],
            'status 429' => [429, 3],
            'status 500' => [500, 3],
            'status 503' => [503, 3],
        ];
    }

    #[DataProvider('rulesStatuses')]
    public function testMetadataRequestsMadeForAnErrorStatus(int $status, int $requests): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $client = $this->makeRecordingClient('https://api.example.com', $sent, array_fill(0, 3, new Response($status)));

        $this->assertRulesFetchFails($client, $status, $requests);
        $this->assertCount($requests, $sent);
    }

    #[DataProvider('rulesStatuses')]
    public function testRulesFileRequestsMadeForAnErrorStatus(int $status, int $attempts): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $responses = [];
        for ($i = 0; $i < 3; $i++) {
            $responses[] = $this->metadataResponse();
            $responses[] = new Response($status);
        }
        $client = $this->makeRecordingClient('https://api.example.com', $sent, $responses);

        $this->assertRulesFetchFails($client, $status, $attempts);
        // Each attempt asks the API where the file is, then downloads it
        $this->assertCount($attempts * 2, $sent);
    }

    public function testStopsRetryingWhenALaterAttemptIsRejected(): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $client = $this->makeRecordingClient(
            'https://api.example.com',
            $sent,
            [new Response(500), new Response(401), new Response(200)],
        );

        $this->assertRulesFetchFails($client, 401, 2);
        $this->assertCount(2, $sent);
    }

    private function assertRulesFetchFails(ApiClient $client, int $status, int $attempts): void
    {
        try {
            $client->getRules();
            $this->fail('Expected the rules request to fail');
        } catch (FetchRulesException $e) {
            $this->assertStringContainsString('after ' . $attempts . ' attempt', $e->getMessage());
            $previous = $e->getPrevious();
            $this->assertInstanceOf(BadResponseException::class, $previous);
            $this->assertSame($status, $previous->getResponse()->getStatusCode());
        }
    }

    public function testReportUsageSendsContextHeader(): void
    {
        $httpClient = Mockery::mock(Client::class);
        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->once()->with(
            'v1/flags/example/usage',
            Mockery::on(function (array $args): bool {
                $encoded = $args['headers']['X-ZEN-CONTEXT'] ?? '';
                $decoded = json_decode((string) $encoded, true);

                return is_array($decoded)
                    && isset($decoded['identifier'])
                    && $decoded['identifier'] === 'abc-123';
            })
        )->andReturn(new Response(200));

        $client = $this->makeClient($httpClient);
        $client->reportUsage('example', Context::single('user', 'abc-123'));
        $client->flushUsageReports();

        $this->expectNotToPerformAssertions();
    }

    public function testReportUsageDoesNotSendHeaderForAnonymousContext(): void
    {
        $httpClient = Mockery::mock(Client::class);
        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->once()->with(
            'v1/flags/example/usage',
            Mockery::on(function (array $args): bool {
                return isset($args['headers']['X-ZEN-CONTEXT']) === false;
            })
        )->andReturn(new Response(200));

        $client = $this->makeClient($httpClient);
        $client->reportUsage('example', new Context('anonymous'));
        $client->flushUsageReports();

        $this->expectNotToPerformAssertions();
    }

    public function testReportUsageSwallowsErrorsAfterRetries(): void
    {
        $httpClient = Mockery::mock(Client::class);
        $exception = $this->guzzleException('network down');

        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->times(3)->andThrow($exception);

        $client = $this->makeClient($httpClient);

        $client->reportUsage('flag-key');
        $client->flushUsageReports();
        $this->expectNotToPerformAssertions();
    }

    public function testClientAgentCanBeOverridden(): void
    {
        $client = new ApiClient(
            environmentToken: 'env-token',
            clientAgent: 'zenmanage-laravel',
        );

        $readClientAgent = \Closure::bind(
            static fn (ApiClient $apiClient): string => $apiClient->clientAgent,
            null,
            ApiClient::class,
        );

        $this->assertSame('zenmanage-laravel', $readClientAgent($client));
    }

    public function testSdkVersionCanBeOverridden(): void
    {
        $client = new ApiClient(
            environmentToken: 'env-token',
            sdkVersion: '9.9.9',
        );

        $readSdkVersion = \Closure::bind(
            static fn (ApiClient $apiClient): string => $apiClient->sdkVersion,
            null,
            ApiClient::class,
        );

        $this->assertSame('9.9.9', $readSdkVersion($client));
    }

    public function testClientHeaderUsesOverrides(): void
    {
        $client = new ApiClient(
            environmentToken: 'env-token',
            clientAgent: 'zenmanage-laravel',
            sdkVersion: '9.9.9',
        );

        $readHttpClient = \Closure::bind(
            static fn (ApiClient $apiClient): Client => $apiClient->httpClient,
            null,
            ApiClient::class,
        );

        $httpClient = $readHttpClient($client);
        $headers = $httpClient->getConfig('headers');

        $this->assertIsArray($headers);
        $this->assertArrayHasKey('X-ZEN-CLIENT-AGENT', $headers);
        $this->assertSame('zenmanage-laravel/9.9.9', $headers['X-ZEN-CLIENT-AGENT']);
    }

    public function testDefaultHeadersDoNotCarryTheApiKey(): void
    {
        $client = new ApiClient(environmentToken: 'env-token');

        $readHttpClient = \Closure::bind(
            static fn (ApiClient $apiClient): Client => $apiClient->httpClient,
            null,
            ApiClient::class,
        );

        $httpClient = $readHttpClient($client);
        $headers = $httpClient->getConfig('headers');

        $this->assertIsArray($headers);
        $this->assertArrayNotHasKey('X-ZEN-API-KEY', $headers);
        $this->assertArrayNotHasKey('X-API-Key', $headers);
    }

    public function testDefaultClientAgentIsRecognized(): void
    {
        $client = new ApiClient(environmentToken: 'env-token');

        $readClientAgent = \Closure::bind(
            static fn (ApiClient $apiClient): string => $apiClient->clientAgent,
            null,
            ApiClient::class,
        );

        $clientAgent = $readClientAgent($client);

        $this->assertContains($clientAgent, ['zenmanage-php', 'zenmanage-laravel']);
    }

    public function testGetRulesRejectsNonHttpsCdnUrl(): void
    {
        $httpClient = Mockery::mock(Client::class);

        /** @var \Mockery\Expectation $get */
        $get = $httpClient->shouldReceive('get');
        $get->times(1)->with('v1/flag-json', Mockery::any())->andReturn(new Response(200, [], json_encode([
            'data' => ['cdn' => 'http://internal-host', 'path' => '/rules.json'],
        ]) ?: ''));

        $client = $this->makeClient($httpClient);

        $this->expectException(InvalidRulesException::class);
        $this->expectExceptionMessageMatches('/HTTPS/i');
        $client->getRules();
    }

    public function testReportUsageSendsDefaultValueHeader(): void
    {
        $httpClient = Mockery::mock(Client::class);
        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->once()->with(
            'v1/flags/example/usage',
            Mockery::on(function (array $args): bool {
                $encoded = $args['headers']['X-ZEN-DEFAULT-VALUE'] ?? '';
                $decoded = json_decode((string) $encoded, true);

                return is_array($decoded) && $decoded === ['example' => 'fallback-value'];
            })
        )->andReturn(new Response(200));

        $client = $this->makeClient($httpClient);
        $client->reportUsage('example', null, 'fallback-value');
        $client->flushUsageReports();

        $this->expectNotToPerformAssertions();
    }

    public function testReportUsageSendsNonStringDefaultValueHeader(): void
    {
        $httpClient = Mockery::mock(Client::class);
        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->once()->with(
            'v1/flags/bool-flag/usage',
            Mockery::on(function (array $args): bool {
                $encoded = $args['headers']['X-ZEN-DEFAULT-VALUE'] ?? '';
                $decoded = json_decode((string) $encoded, true);

                return is_array($decoded) && $decoded === ['bool-flag' => false];
            })
        )->andReturn(new Response(200));

        $client = $this->makeClient($httpClient);
        $client->reportUsage('bool-flag', null, false);
        $client->flushUsageReports();

        $this->expectNotToPerformAssertions();
    }

    public function testReportUsageDoesNotSendDefaultValueHeaderWhenNotProvided(): void
    {
        $httpClient = Mockery::mock(Client::class);
        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->once()->with(
            'v1/flags/example/usage',
            Mockery::on(function (array $args): bool {
                return isset($args['headers']['X-ZEN-DEFAULT-VALUE']) === false;
            })
        )->andReturn(new Response(200));

        $client = $this->makeClient($httpClient);
        $client->reportUsage('example');
        $client->flushUsageReports();

        $this->expectNotToPerformAssertions();
    }

    public function testReportUsageUrlEncodesFlagKey(): void
    {
        $httpClient = Mockery::mock(Client::class);

        /** @var \Mockery\Expectation $post */
        $post = $httpClient->shouldReceive('post');
        $post->once()->with('v1/flags/flag%2Fwith%2Fslashes/usage', Mockery::any())->andReturn(new Response(200));

        $client = $this->makeClient($httpClient);
        $client->reportUsage('flag/with/slashes');
        $client->flushUsageReports();

        $this->expectNotToPerformAssertions();
    }

    /**
     * @return array<string, array{string, string}> The endpoint, then the prefix every API request starts with.
     */
    public static function apiEndpoints(): array
    {
        return [
            'no path' => ['https://api.example.com', 'https://api.example.com'],
            'no path, trailing slash' => ['https://api.example.com/', 'https://api.example.com'],
            'port and no path' => ['http://127.0.0.1:8080', 'http://127.0.0.1:8080'],
            'path' => ['http://host/prefix', 'http://host/prefix'],
            'path, trailing slash' => ['http://host/prefix/', 'http://host/prefix'],
            'nested path' => ['http://host/gateway/zenmanage', 'http://host/gateway/zenmanage'],
            'path and query' => ['http://host/prefix?x=1', 'http://host/prefix'],
            'path and fragment' => ['http://host/prefix#section', 'http://host/prefix'],
        ];
    }

    #[DataProvider('apiEndpoints')]
    public function testRulesRequestKeepsEndpointPath(string $apiEndpoint, string $prefix): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $client = $this->makeRecordingClient($apiEndpoint, $sent, [
            $this->metadataResponse(),
            new Response(200, [], $this->rulesFixture()),
        ]);

        $client->getRules();

        $this->assertSame(
            [$prefix . '/v1/flag-json', 'https://cdn.example.com/rules.json'],
            $this->urls($sent),
        );
    }

    #[DataProvider('apiEndpoints')]
    public function testUsageRequestKeepsEndpointPath(string $apiEndpoint, string $prefix): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $client = $this->makeRecordingClient($apiEndpoint, $sent, [new Response(200)]);

        $client->reportUsage('flag/key');
        $client->flushUsageReports();

        $this->assertSame([$prefix . '/v1/flags/flag%2Fkey/usage'], $this->urls($sent));
    }

    public function testApiKeyIsSentToTheApiAndNotToTheCdn(): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $client = $this->makeRecordingClient('https://api.example.com', $sent, [
            $this->metadataResponse(),
            new Response(200, [], $this->rulesFixture()),
            new Response(200),
        ]);

        $client->getRules();
        $client->reportUsage('flag-key');
        $client->flushUsageReports();

        [$metadata, $rules, $usage] = array_values($sent->getArrayCopy());
        $this->assertSame('env-token', $metadata->getHeaderLine('X-ZEN-API-KEY'));
        $this->assertSame('env-token', $usage->getHeaderLine('X-ZEN-API-KEY'));
        $this->assertSame('cdn.example.com', $rules->getUri()->getHost());
        $this->assertFalse($rules->hasHeader('X-ZEN-API-KEY'));
        $this->assertSame($metadata->getHeaderLine('X-ZEN-CLIENT-AGENT'), $rules->getHeaderLine('X-ZEN-CLIENT-AGENT'));
    }

    private function metadataResponse(): Response
    {
        return new Response(200, [], json_encode([
            'data' => ['cdn' => 'https://cdn.example.com', 'path' => '/rules.json'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param \ArrayObject<int, RequestInterface> $sent
     * @return array<int, string>
     */
    private function urls(\ArrayObject $sent): array
    {
        return array_map(static fn (RequestInterface $request): string => (string) $request->getUri(), $sent->getArrayCopy());
    }

    /**
     * An ApiClient that records each request it sends. Requests use the base URI and default
     * headers the SDK configures for this endpoint, and are answered from the queued responses.
     *
     * @param \ArrayObject<int, RequestInterface> $sent
     * @param list<Response> $responses
     */
    private function makeRecordingClient(string $apiEndpoint, \ArrayObject $sent, array $responses): ApiClient
    {
        $readHttpClient = \Closure::bind(
            static fn (ApiClient $apiClient): Client => $apiClient->httpClient,
            null,
            ApiClient::class,
        );
        $defaultClient = $readHttpClient(new ApiClient(environmentToken: 'env-token', apiEndpoint: $apiEndpoint));
        $baseUri = $defaultClient->getConfig('base_uri');
        $this->assertInstanceOf(UriInterface::class, $baseUri);
        $configured = $defaultClient->getConfig('headers');
        $this->assertIsArray($configured);
        $headers = [];
        foreach ($configured as $name => $value) {
            $this->assertIsString($value);
            $headers[(string) $name] = $value;
        }

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use ($sent): RequestInterface {
            $sent->append($request);

            return $request;
        }));

        return new ApiClient(
            environmentToken: 'env-token',
            apiEndpoint: $apiEndpoint,
            httpClient: new Client(['base_uri' => $baseUri, 'headers' => $headers, 'handler' => $stack]),
        );
    }
}
