<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

use Zenmanage\Flags\Context\Context;

/**
 * Interface for flag manager implementations.
 */
interface FlagManagerInterface
{
    /**
     * Get all available flags, and the entries of the defaults collection for flags that are missing.
     *
     * When the rules can't be loaded and there are none from before, these are the defaults, or nothing without any.
     *
     * @return Flag[]
     */
    public function all(): array;

    /**
     * Get a single flag by its key.
     *
     * @param mixed $default Optional default value if flag is not found
     */
    public function single(string $key, mixed $default = null): Flag;

    /**
     * Return a copy of this manager with the evaluation context set.
     *
     * A manager and every copy made from it share the rules. When one of them loads or refreshes the rules, all of them
     * evaluate with the new ones, also copies made before.
     */
    public function withContext(Context $context): self;

    /**
     * Return a copy of this manager with default values set.
     *
     * It shares the rules with this manager, as a copy from withContext() does.
     */
    public function withDefaults(DefaultsCollection $defaults): self;

    /**
     * Report usage of a flag.
     *
     * @param string $key The flag key
     * @param Context|null $context Optional context to send for tracking
     * @param mixed $defaultValue Optional default value the caller fell back to, sent for persistence
     */
    public function reportUsage(string $key, ?Context $context = null, mixed $defaultValue = null): void;

    /**
     * Load the rules from the API now, for this manager and every copy of it.
     *
     * It always asks the API, also during the wait after a failed load. If that fails it throws, evaluations go on with
     * the rules they had, and none of them asks again for 30 seconds, or for the cache TTL if that is shorter.
     */
    public function refreshRules(): void;
}
