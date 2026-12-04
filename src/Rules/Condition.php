<?php

declare(strict_types=1);

namespace Zenmanage\Rules;

use JsonSerializable;

/**
 * Represents a condition within a rule (criteria for matching).
 */
final class Condition implements JsonSerializable
{
    /**
     * @param ConditionValue[] $values
     */
    public function __construct(
        private readonly string $selector,
        private readonly ?string $selectorSubtype,
        private readonly string $comparer,
        private readonly array $values,
        private readonly bool $valuesReadable = true,
    ) {
    }

    public function getSelector(): string
    {
        return $this->selector;
    }

    public function getSelectorSubtype(): ?string
    {
        return $this->selectorSubtype;
    }

    public function getComparer(): string
    {
        return $this->comparer;
    }

    /**
     * @return ConditionValue[]
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * Whether the values were all read. False when they were missing, not a list, or held an entry this release
     * can't read, none of which is the same as an empty list.
     */
    public function hasReadableValues(): bool
    {
        return $this->valuesReadable;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $selector = isset($data['selector']) && is_string($data['selector']) ? $data['selector'] : '';
        $rawValues = isset($data['values']) === true && is_array($data['values']) === true ? $data['values'] : null;

        // A single object is not a list of targets or members.
        if ($selector !== 'attribute' && $rawValues !== null && array_is_list($rawValues) === false) {
            $rawValues = null;
        }

        $values = [];
        $valuesReadable = $rawValues !== null;

        if ($rawValues !== null) {
            foreach ($rawValues as $valueData) {
                if (
                    is_string($valueData) === false
                    && (is_array($valueData) === false || is_string($valueData['identifier'] ?? null) === false)
                ) {
                    $valuesReadable = false;
                }

                // Handle both object format (segment/context) and string format (attribute)
                if (is_array($valueData) === true) {
                    $values[] = ConditionValue::fromArray($valueData);
                } elseif (is_string($valueData) === true) {
                    // For attribute selector, values are plain strings
                    // Convert to ConditionValue format without a type
                    $values[] = new ConditionValue($valueData, null);
                }
            }
        }

        $comparer = isset($data['comparer']) && is_string($data['comparer']) ? $data['comparer'] : '';

        return new self(
            selector: $selector,
            selectorSubtype: isset($data['selector_subtype']) && is_string($data['selector_subtype']) ? $data['selector_subtype'] : null,
            comparer: $comparer,
            values: $values,
            valuesReadable: $valuesReadable,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $values = array_map(static fn (ConditionValue $value): array => $value->jsonSerialize(), $this->values);

        // A condition read back from the cache must evaluate as it did before. A null entry stands for what couldn't be
        // read, beside the values that could. With none that could, the whole list is null, which isn't an empty list.
        if ($this->valuesReadable === false) {
            $values = $values === [] ? null : [...array_values($values), null];
        }

        return [
            'selector' => $this->selector,
            'selector_subtype' => $this->selectorSubtype,
            'comparer' => $this->comparer,
            'values' => $values,
        ];
    }
}
