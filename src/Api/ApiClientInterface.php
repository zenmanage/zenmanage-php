<?php

declare(strict_types=1);

namespace Zenmanage\Api;

use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Flags\Context\Context;

/**
 * Interface for API client implementations.
 */
interface ApiClientInterface
{
    /**
     * Fetch all rules from the Zenmanage API.
     */
    public function getRules(): RulesResponse;

    /**
     * Report usage of a flag (optional analytics). Must not delay the caller or throw: ApiClient
     * queues the report and sends it later.
     *
     * @param string $flagKey The flag key
     * @param Context|null $context Optional context to send for tracking
     * @param mixed $defaultValue Optional default value the caller fell back to, sent for persistence
     */
    public function reportUsage(string $flagKey, ?Context $context = null, mixed $defaultValue = null): void;
}
