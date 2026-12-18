<?php

declare(strict_types=1);

namespace Zenmanage\Api\Response;

use Zenmanage\Exception\InvalidRulesException;
use Zenmanage\Flags\Flag;
use Zenmanage\Rules\IdentifierHash;

/**
 * Represents the response from the rules API endpoint.
 */
final class RulesResponse
{
    /**
     * @param Flag[] $flags
     */
    public function __construct(
        private readonly string $version,
        private readonly array $flags,
        private readonly ?IdentifierHash $identifierHash = null,
    ) {
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * @return Flag[]
     */
    public function getFlags(): array
    {
        return $this->flags;
    }

    /**
     * The marker of a file that lists the identifiers of its context and segment rules as digests, or null when it
     * doesn't. It is read together with the flags: its salt is what made those digests.
     */
    public function getIdentifierHash(): ?IdentifierHash
    {
        return $this->identifierHash;
    }

    /**
     * Get a flag by its key.
     */
    public function getFlagByKey(string $key): ?Flag
    {
        foreach ($this->flags as $flag) {
            if ($flag->getKey() === $key) {
                return $flag;
            }
        }

        return null;
    }

    /**
     * Parse the API response JSON into a RulesResponse object.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (isset($data['version']) === false) {
            throw new InvalidRulesException('Rules response missing "version" field');
        }

        if (isset($data['flags']) === false || is_array($data['flags']) === false) {
            throw new InvalidRulesException('Rules response missing or invalid "flags" field');
        }

        $flags = [];

        foreach ($data['flags'] as $flagData) {
            if (is_array($flagData) === false) {
                continue;
            }

            try {
                $flags[] = Flag::fromArray($flagData);
            } catch (\Exception $e) {
                // Skip invalid flags but log the error
                // In production, you might want to use a logger here
                continue;
            }
        }

        $version = $data['version'];
        if (is_string($version) === false) {
            $version = '';
        }

        return new self(
            version: $version,
            flags: $flags,
            identifierHash: IdentifierHash::fromMarker($data['identifier_hash'] ?? null),
        );
    }
}
