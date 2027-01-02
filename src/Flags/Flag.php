<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

use JsonSerializable;
use Zenmanage\Rules\IdentifierHash;
use Zenmanage\Rules\Rule;

/**
 * Represents a feature flag with its metadata, rules, and target value.
 *
 * A flag from all() reports its usage the first time isEnabled(), getValue() or one of the as methods is called on it.
 * Nothing else on it reports.
 */
final class Flag implements JsonSerializable
{
    /**
     * The reports of flags from all() whose value wasn't read yet, by the token of the flag.
     *
     * They are kept out of the flag because a closure can't be serialized, and would make two equal flags differ.
     *
     * @var \WeakMap<object, \Closure(): void>|null
     */
    private static ?\WeakMap $unsentReports = null;

    /**
     * An empty object that a flag has in common with its clones, so that they share one report.
     */
    private ?object $reportToken = null;

    /**
     * @param Rule[] $rules
     */
    public function __construct(
        private readonly string $version,
        private readonly string $type,
        private readonly string $key,
        private readonly string $name,
        private readonly Target $target,
        private readonly array $rules,
        private readonly ?Rollout $rollout = null,
        private readonly ?IdentifierHash $identifierHash = null,
    ) {
        $this->reportToken = new \stdClass();
    }

    /**
     * A copy of this flag that calls $report the first time its value is read.
     *
     * @internal
     *
     * @param \Closure(): void $report
     */
    public function reportingWhenRead(\Closure $report): self
    {
        $flag = clone $this;
        $flag->reportToken = new \stdClass();

        self::$unsentReports ??= new \WeakMap();
        self::$unsentReports[$flag->reportToken] = $report;

        return $flag;
    }

    private function markRead(): void
    {
        if ($this->reportToken === null || isset(self::$unsentReports[$this->reportToken]) === false) {
            return;
        }

        $report = self::$unsentReports[$this->reportToken];
        unset(self::$unsentReports[$this->reportToken]);

        $report();
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTarget(): Target
    {
        return $this->target;
    }

    /**
     * @return Rule[]
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function getRollout(): ?Rollout
    {
        return $this->rollout;
    }

    /**
     * The marker of the rules file this flag is evaluated from, when that file lists the identifiers of its context and
     * segment rules as digests. Null when they are not hashed. It belongs to the file, not to the flag, so it is not
     * part of what the flag serializes to.
     */
    public function getIdentifierHash(): ?IdentifierHash
    {
        return $this->identifierHash;
    }

    /**
     * Check if this flag is of type boolean and is enabled (true).
     */
    public function isEnabled(): bool
    {
        $this->markRead();

        if ($this->type !== 'boolean') {
            return false;
        }

        $value = $this->target->getValue()->getValue();

        if (is_array($value) === true && isset($value['boolean']) === true) {
            return (bool) $value['boolean'];
        }

        return (bool) $value;
    }

    /**
     * Get the flag value as a boolean.
     */
    public function asBool(): bool
    {
        $this->markRead();

        $value = $this->target->getValue()->getValue();

        if (is_array($value) === true && isset($value['boolean']) === true) {
            return (bool) $value['boolean'];
        }

        return (bool) $value;
    }

    /**
     * Get the flag value as a string.
     */
    public function asString(): string
    {
        $this->markRead();

        $value = $this->target->getValue()->getValue();

        if (is_array($value) === true && isset($value['string']) === true && is_scalar($value['string']) === true) {
            return (string) $value['string'];
        }

        if (is_string($value) === true) {
            return $value;
        }

        if (is_scalar($value) === true) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Get the flag value as a number.
     */
    public function asNumber(): int|float
    {
        $this->markRead();

        $value = $this->target->getValue()->getValue();

        if (is_array($value) === true && isset($value['number']) === true && is_numeric($value['number']) === true) {
            return $value['number'] + 0;
        }

        if (is_numeric($value) === true) {
            return $value + 0;
        }

        return 0;
    }

    /**
     * Get the flag value as a JSON-decoded array (covers both JSON objects and
     * JSON arrays — this SDK decodes both as PHP arrays, matching how the rest
     * of the codebase parses API responses).
     *
     * Returns an empty array for a non-json flag, or for a json flag whose
     * decoded value isn't itself an array (e.g. a bare JSON scalar) — the same
     * "safe zero value" fallback asString()/asNumber() use for their types.
     *
     * @return array<mixed>
     */
    public function asJson(): array
    {
        $this->markRead();

        $value = $this->target->getValue()->getValue();

        if (is_array($value) === true && is_array($value['json'] ?? null) === true) {
            return $value['json'];
        }

        return [];
    }

    /**
     * Get the raw flag value.
     */
    public function getValue(): mixed
    {
        $this->markRead();

        return $this->target->getValue()->getValue();
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rules = [];

        if (isset($data['rules']) === true && is_array($data['rules']) === true) {
            foreach ($data['rules'] as $ruleData) {
                if (is_array($ruleData) === false) {
                    continue;
                }

                $rules[] = Rule::fromArray($ruleData);
            }
        }

        $version = isset($data['version']) && is_string($data['version']) ? $data['version'] : '';
        // A flag with no type is left empty, not guessed, so FlagManager skips it.
        $type = isset($data['type']) === true && is_string($data['type']) === true ? $data['type'] : '';
        $key = isset($data['key']) && is_string($data['key']) ? $data['key'] : '';
        $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : '';

        $rollout = null;
        if (isset($data['rollout']) === true && is_array($data['rollout']) === true) {
            $rollout = Rollout::fromArray($data['rollout']);
        }

        return new self(
            version: $version,
            type: $type,
            key: $key,
            name: $name,
            target: Target::fromArray(is_array($data['target'] ?? null) ? $data['target'] : []),
            rules: $rules,
            rollout: $rollout,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [
            'version' => $this->version,
            'type' => $this->type,
            'key' => $this->key,
            'name' => $this->name,
            'target' => $this->target->jsonSerialize(),
            'rules' => array_map(fn ($r) => $r->jsonSerialize(), $this->rules),
        ];

        if ($this->rollout !== null) {
            $data['rollout'] = $this->rollout->jsonSerialize();
        }

        return $data;
    }

    public function __toString(): string
    {
        return $this->key;
    }
}
