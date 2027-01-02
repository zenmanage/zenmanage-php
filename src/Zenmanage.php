<?php

declare(strict_types=1);

namespace Zenmanage;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Zenmanage\Api\ApiClient;
use Zenmanage\Api\PendingUsageReports;
use Zenmanage\Cache\CacheInterface;
use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Cache\NullCache;
use Zenmanage\Config\Config;
use Zenmanage\Exception\ConfigurationException;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Flags\FlagManagerInterface;
use Zenmanage\Rules\RuleEngine;

/**
 * Main entry point for the Zenmanage SDK.
 */
final class Zenmanage
{
    private readonly FlagManagerInterface $flagManager;

    public function __construct(
        Config $config,
        ?LoggerInterface $logger = null,
    ) {
        $logger = $logger ?? new NullLogger();

        // The app's own cache, or one of the configured backend
        $cache = $config->getCache() ?? $this->createCache($config);

        // Create API client
        $apiClient = new ApiClient(
            environmentToken: $config->getEnvironmentToken(),
            apiEndpoint: $config->getApiEndpoint(),
            logger: $logger,
            enableUsageReporting: $config->isUsageReportingEnabled(),
            sdkVersion: $config->getSdkVersion(),
            clientAgent: $config->getClientAgent(),
        );

        // Create rule engine
        $ruleEngine = new RuleEngine();

        // Create flag manager
        $this->flagManager = new FlagManager(
            apiClient: $apiClient,
            cache: $cache,
            ruleEngine: $ruleEngine,
            cacheTtl: $config->getCacheTtl(),
            logger: $logger,
        );
    }

    /**
     * Get the flag manager instance for flag evaluation.
     * Use withContext() on the returned FlagManager to send context to the API.
     */
    public function flags(): FlagManagerInterface
    {
        return $this->flagManager;
    }

    /**
     * Send the queued usage reports now, from every client in this process.
     *
     * Reports are sent by themselves when the script ends, after the response where PHP can finish it
     * first. A long-running process, such as a queue worker or a daemon, calls this between pieces of
     * work. It waits for the reports to be sent, and never throws.
     */
    public static function flushUsageReports(): void
    {
        PendingUsageReports::flush();
    }

    /**
     * Create a cache instance based on configuration.
     */
    private function createCache(Config $config): CacheInterface
    {
        return match ($config->getCacheBackend()) {
            'filesystem' => new FileSystemCache(
                $config->getCacheDirectory() ?? throw new ConfigurationException('Cache directory required for filesystem cache'),
            ),
            'memory' => new InMemoryCache(),
            'null' => new NullCache(),
            default => throw new ConfigurationException('Invalid cache backend: ' . $config->getCacheBackend()),
        };
    }
}
