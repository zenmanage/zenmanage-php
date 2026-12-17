<?php

declare(strict_types=1);

namespace Zenmanage\Rules;

use JsonSerializable;

/**
 * Represents a value that a rule or target returns.
 */
final class RuleValue implements JsonSerializable
{
    public function __construct(
        private readonly string $version,
        private readonly mixed $value,
    ) {
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    /**
     * Whether there is anything in the value at all, readable or not. A rule or target with no value, or an empty
     * wrapper, has nothing to serve; one that holds a value this SDK can't read has content but isn't readable.
     */
    public function hasContent(): bool
    {
        return $this->value !== null && $this->value !== [];
    }

    /**
     * Whether the value is a wrapper holding a value of the flag's type. The API keys a value by that type, so a
     * value under any other key, such as {"duration": "PT5S"}, or of another shape can't be served.
     */
    public function isReadableAs(string $type): bool
    {
        if (is_array($this->value) === false || array_key_exists($type, $this->value) === false) {
            return false;
        }

        $inner = $this->value[$type];

        return match ($type) {
            'boolean' => is_bool($inner),
            'string' => is_string($inner),
            'number' => is_int($inner) || is_float($inner),
            'json' => is_array($inner),
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $version = isset($data['version']) && is_string($data['version']) ? $data['version'] : '';

        return new self(
            version: $version,
            value: $data['value'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'version' => $this->version,
            'value' => $this->value,
        ];
    }
}
