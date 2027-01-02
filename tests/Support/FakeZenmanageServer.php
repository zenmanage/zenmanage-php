<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Zenmanage\Api\ApiClient;

/**
 * The API and the CDN behind the SDK's real API client, without a network. The flag `color` of each environment has the
 * token as its value, with the number of the load.
 */
final class FakeZenmanageServer
{
    public const ENDPOINT = 'https://api.zenmanage.com';

    private const MOST_REQUESTS = 20;

    /** How often the rules were asked for, in all environments. */
    public int $asked = 0;

    public bool $isDown = false;

    public function client(string $token, string $endpoint = self::ENDPOINT): ApiClient
    {
        $answer = fn (RequestInterface $request): Response => $this->answer($request, $token);
        $http = new Client([
            'base_uri' => rtrim($endpoint, '/') . '/',
            'handler' => new MockHandler(array_fill(0, self::MOST_REQUESTS, $answer)),
        ]);

        return new ApiClient(environmentToken: $token, apiEndpoint: $endpoint, enableUsageReporting: false, httpClient: $http);
    }

    private function answer(RequestInterface $request, string $token): Response
    {
        if ($request->getUri()->getHost() === 'cdn.example.com') {
            return self::json(FakeApi::file("{$token} {$this->asked}"));
        }

        $this->asked++;

        // The SDK doesn't try this status again, so a test doesn't have to wait
        return $this->isDown === true
            ? throw new ClientException('Down', $request, new Response(403))
            : self::json(['data' => ['cdn' => 'https://cdn.example.com', 'path' => '/rules.json']]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): Response
    {
        return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
