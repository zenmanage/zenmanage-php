<?php

declare(strict_types=1);

namespace Zenmanage\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Exception\FetchRulesException;
use Zenmanage\Exception\InvalidRulesException;
use Zenmanage\Flags\Context\Context;

/**
 * API client for communicating with the Zenmanage service.
 */
final class ApiClient implements ApiClientInterface
{
    private const DEFAULT_API_ENDPOINT = 'https://api.zenmanage.com';
    private const RULES_PATH = 'v1/flag-json';
    private const MAX_RETRIES = 3;
    private const RETRY_DELAY_MS = 100;
    /** A bad key, a suspended account or a missing route answers the same however often it is asked */
    private const FINAL_RULES_STATUSES = [401, 403, 404];
    private const USAGE_TIMEOUT_SECONDS = 5.0;
    private const MAX_QUEUED_USAGE_REPORTS = 1000;
    private const DEFAULT_SDK_VERSION = '5.6.0';
    private const ENVIRONMENT_HASH_LENGTH = 16;
    private const PHP_CLIENT_AGENT = 'zenmanage-php';
    private const LARAVEL_CLIENT_AGENT = 'zenmanage-laravel';

    private readonly Client $httpClient;
    private readonly string $clientAgent;
    private readonly string $sdkVersion;

    /** @var list<array{key: string, headers: array<string, string>}> */
    private array $usageQueue = [];

    private bool $usageQueueFull = false;

    public function __construct(
        private readonly string $environmentToken,
        private readonly string $apiEndpoint = self::DEFAULT_API_ENDPOINT,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $enableUsageReporting = true,
        ?string $sdkVersion = null,
        ?Client $httpClient = null,
        ?string $clientAgent = null,
    ) {
        $this->clientAgent = $this->resolveClientAgent($clientAgent);
        $this->sdkVersion = $this->resolveSdkVersion($sdkVersion);

        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => $this->baseUri(),
            'timeout' => 10.0,
            'headers' => [
                'Accept' => 'application/json',
                'X-ZEN-CLIENT-AGENT' => $this->clientAgent . '/' . $this->sdkVersion,
            ],
        ]);
    }

    /**
     * Tells environments apart in a cache they share, without giving away the token. Every SDK makes it the same way.
     *
     * @internal
     */
    public function environmentHash(): string
    {
        $environment = rtrim($this->apiEndpoint, '/') . '|' . $this->environmentToken;

        return substr(hash('sha256', $environment), 0, self::ENVIRONMENT_HASH_LENGTH);
    }

    /**
     * The endpoint with its path ending in one slash. Request paths are relative to it, so a path
     * on the endpoint, such as a proxy prefix, is kept. A query or fragment means nothing on a
     * base URI, so it is left out.
     */
    private function baseUri(): string
    {
        $endpoint = new Uri($this->apiEndpoint);

        return (string) $endpoint
            ->withPath(rtrim($endpoint->getPath(), '/') . '/')
            ->withQuery('')
            ->withFragment('');
    }

    /**
     * Headers for requests to the API. The key is not a default header, because the same client
     * downloads the rules file from the CDN, which has no use for it.
     *
     * @return array<string, string>
     */
    private function apiHeaders(): array
    {
        return ['X-ZEN-API-KEY' => $this->environmentToken];
    }

    private function resolveClientAgent(?string $clientAgent): string
    {
        if ($clientAgent !== null && $clientAgent !== '') {
            return $clientAgent;
        }

        if (defined('LARAVEL_START') || class_exists('Illuminate\\Foundation\\Application')) {
            return self::LARAVEL_CLIENT_AGENT;
        }

        return self::PHP_CLIENT_AGENT;
    }

    private function resolveSdkVersion(?string $sdkVersion): string
    {
        if ($sdkVersion !== null && $sdkVersion !== '') {
            return $sdkVersion;
        }

        if (class_exists(\Composer\InstalledVersions::class) === true) {
            try {
                if (\Composer\InstalledVersions::isInstalled('zenmanage/zenmanage-php') === true) {
                    $version = \Composer\InstalledVersions::getPrettyVersion('zenmanage/zenmanage-php');

                    if (is_string($version) === true && $version !== '') {
                        return $version;
                    }
                }
            } catch (\Throwable) {
                // Fallback to default when composer metadata is unavailable.
            }
        }

        return self::DEFAULT_SDK_VERSION;
    }

    public function getRules(): RulesResponse
    {
        $lastException = null;

        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            try {
                return $this->fetchRulesWithRetry($attempt);
            } catch (InvalidRulesException $e) {
                throw $e;
            } catch (GuzzleException $e) {
                $lastException = $e;

                if ($e instanceof ClientException
                    && in_array($e->getResponse()->getStatusCode(), self::FINAL_RULES_STATUSES, true) === true) {
                    $this->throwFetchRulesException($e, $attempt + 1);
                }

                $this->handleRetryDelay($attempt, $e);
            }
        }

        return $this->throwFetchRulesException($lastException, self::MAX_RETRIES);
    }

    /**
     * Queue a usage report. It is sent when the script ends, or by flushUsageReports().
     */
    public function reportUsage(string $flagKey, ?Context $context = null, mixed $defaultValue = null): void
    {
        if ($this->enableUsageReporting === false) {
            $this->logQuietly('debug', 'Usage reporting disabled, skipping API call', [
                'key' => $flagKey,
            ]);

            return;
        }

        if (count($this->usageQueue) >= self::MAX_QUEUED_USAGE_REPORTS) {
            if ($this->usageQueueFull === false) {
                $this->usageQueueFull = true;
                $this->logQuietly('warning', 'Usage report queue is full, dropping new reports until it is flushed', [
                    'limit' => self::MAX_QUEUED_USAGE_REPORTS,
                ]);
            }

            return;
        }

        // Encoded now, so the report describes the context as it was when the flag was read
        $this->usageQueue[] = ['key' => $flagKey, 'headers' => $this->usageHeaders($flagKey, $context, $defaultValue)];

        PendingUsageReports::add($this);
    }

    /**
     * Send the queued usage reports now. Never throws.
     */
    public function flushUsageReports(): void
    {
        PendingUsageReports::remove($this);

        $reports = $this->usageQueue;
        $this->usageQueue = [];
        $this->usageQueueFull = false;

        foreach ($reports as $index => $report) {
            try {
                if ($this->sendUsageReport($report['key'], $report['headers']) === true) {
                    continue;
                }
            } catch (\Throwable $e) {
                // Not an HTTP failure, such as a logger or a custom client throwing
                $this->logQuietly('warning', 'Failed to report flag usage', [
                    'key' => $report['key'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            // Trying the rest would hold the process for another round of timeouts each
            $dropped = count($reports) - $index - 1;

            if ($dropped > 0) {
                $this->logQuietly('warning', 'Usage reporting is failing, dropping the other queued reports', [
                    'dropped' => $dropped,
                ]);
            }

            return;
        }
    }

    /**
     * @return array<string, string>
     */
    private function usageHeaders(string $flagKey, ?Context $context, mixed $defaultValue): array
    {
        $headers = [];

        if ($context !== null && $this->shouldSendContext($context) === true) {
            $encodedContext = json_encode($context->jsonSerialize());
            if ($encodedContext !== false) {
                $headers['X-ZEN-CONTEXT'] = $encodedContext;
            }
        }

        if ($defaultValue !== null) {
            $encodedDefaultValue = json_encode([$flagKey => $defaultValue]);
            if ($encodedDefaultValue !== false) {
                $headers['X-ZEN-DEFAULT-VALUE'] = $encodedDefaultValue;
            }
        }

        return $headers;
    }

    /**
     * Send one usage report, with retries. A failure is logged, never thrown: usage reporting shouldn't
     * break the application.
     *
     * @param array<string, string> $headers
     *
     * @return bool false when other reports would fail the same way: no usable answer, or the key was rejected
     */
    private function sendUsageReport(string $flagKey, array $headers): bool
    {
        $attempt = 0;

        while (true) {
            try {
                $this->logQuietly('debug', 'Reporting flag usage', [
                    'key' => $flagKey,
                    'attempt' => $attempt + 1,
                ]);

                $this->httpClient->post('v1/flags/' . rawurlencode($flagKey) . '/usage', [
                    // The key is added here, so it is never held in the queue
                    'headers' => $this->apiHeaders() + $headers,
                    'timeout' => self::USAGE_TIMEOUT_SECONDS,
                    // A client passed in with this off would count an error answer as sent
                    'http_errors' => true,
                ]);

                $this->logQuietly('info', 'Successfully reported flag usage', ['key' => $flagKey]);

                return true;
            } catch (GuzzleException $e) {
                $attempt++;

                if ($attempt >= self::MAX_RETRIES) {
                    $this->logQuietly('warning', 'Failed to report flag usage after all retries', [
                        'key' => $flagKey,
                        'attempts' => self::MAX_RETRIES,
                        'error' => $e->getMessage(),
                    ]);

                    // A 4xx answer is about this report alone, unless it rejects the key or asks to slow down
                    return $e instanceof ClientException
                        && in_array($e->getResponse()->getStatusCode(), [401, 403, 429], true) === false;
                }

                $delay = self::RETRY_DELAY_MS * (2 ** ($attempt - 1)); // Exponential backoff
                $this->logQuietly('debug', 'Failed to report usage, retrying', [
                    'key' => $flagKey,
                    'attempt' => $attempt,
                    'delay_ms' => $delay,
                    'error' => $e->getMessage(),
                ]);

                usleep($delay * 1000);
            }
        }
    }

    /**
     * Log on the usage reporting path, where a logger that throws must not stop the queue or the application.
     *
     * @param array<string, mixed> $context
     */
    private function logQuietly(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) {
            // Nowhere left to report it
        }
    }

    private function shouldSendContext(Context $context): bool
    {
        return (
            $context->getType() === 'anonymous'
            && $context->getName() === null
            && $context->getIdentifier() === null
            && $context->getAttributes() === []
        ) === false;
    }

    /**
     * Fetch rules from API and CDN with logging.
     */
    private function fetchRulesWithRetry(int $attempt): RulesResponse
    {
        $this->logger->debug('Fetching rules metadata from API', [
            'endpoint' => $this->baseUri() . self::RULES_PATH,
            'attempt' => $attempt + 1,
        ]);

        $rulesUrl = $this->getCdnRulesUrl();

        $this->logger->debug('Fetching rules from CDN', [
            'url' => $rulesUrl,
        ]);

        $rulesBody = (string) $this->httpClient->get($rulesUrl)->getBody();

        $this->logger->info('Successfully fetched rules from CDN', [
            'size' => strlen($rulesBody),
        ]);

        $data = json_decode($rulesBody, true);

        if (is_array($data) === false) {
            throw new InvalidRulesException('Rules JSON is not valid');
        }

        return RulesResponse::fromArray($data);
    }

    /**
     * Get the CDN URL for rules from the API metadata endpoint.
     */
    private function getCdnRulesUrl(): string
    {
        $response = $this->httpClient->get(self::RULES_PATH, ['headers' => $this->apiHeaders()]);
        $body = (string) $response->getBody();

        $metadata = json_decode($body, true);

        if (is_array($metadata) === false || is_array($metadata['data'] ?? null) === false) {
            throw new InvalidRulesException('API response is not valid JSON');
        }

        $metadataData = $metadata['data'];

        if (isset($metadataData['cdn'], $metadataData['path']) === false) {
            throw new InvalidRulesException('API response missing cdn or path fields');
        }

        $cdn = $metadataData['cdn'];
        $path = $metadataData['path'];

        if (is_string($cdn) === false || is_string($path) === false) {
            throw new InvalidRulesException('cdn or path fields are not strings');
        }

        if (str_starts_with($cdn, 'https://') === false) {
            throw new InvalidRulesException('CDN URL must use HTTPS');
        }

        return $cdn . $path;
    }

    /**
     * Handle retry delay with exponential backoff.
     */
    private function handleRetryDelay(int $attempt, GuzzleException $e): void
    {
        if ($attempt + 1 < self::MAX_RETRIES) {
            $delay = self::RETRY_DELAY_MS * (2 ** $attempt); // Exponential backoff
            $this->logger->warning('Failed to fetch rules, retrying', [
                'attempt' => $attempt + 1,
                'delay_ms' => $delay,
                'error' => $e->getMessage(),
            ]);

            usleep($delay * 1000);
        }
    }

    /**
     * @throws FetchRulesException
     */
    private function throwFetchRulesException(?GuzzleException $lastException, int $attempts): never
    {
        $this->logger->error('Failed to fetch rules', [
            'attempts' => $attempts,
            'error' => $lastException?->getMessage(),
        ]);

        throw new FetchRulesException(
            'Failed to fetch rules from API after ' . $attempts . ($attempts === 1 ? ' attempt' : ' attempts'),
            0,
            $lastException,
        );
    }
}
