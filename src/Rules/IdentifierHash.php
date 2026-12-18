<?php

declare(strict_types=1);

namespace Zenmanage\Rules;

use JsonSerializable;

/**
 * The marker a rules file carries when the identifiers its context and segment rules list are digests, not the
 * identifiers themselves.
 *
 * The salt is public: it is in every payload of the environment. Hashing keeps the list of targeted identifiers from
 * being read, but doesn't stop anyone confirming an identifier they already have.
 */
final class IdentifierHash implements JsonSerializable
{
    /**
     * The one algorithm this release can match. Its name covers the whole function: SHA-256 of the UTF-8 bytes of
     * salt + ":" + identifier, written as 64 lowercase hex characters.
     */
    public const ALGORITHM_SHA256 = 'sha256';

    /**
     * @param string $algorithm The name the file gave, or '' when it gave none or not a string
     * @param string $salt The salt as text, or '' when the file gave none or not a string
     */
    public function __construct(
        private readonly string $algorithm,
        private readonly string $salt,
    ) {
    }

    /**
     * Read the marker of a rules file, from the value of its `identifier_hash` field.
     *
     * Returns null when the identifiers are not hashed (no marker). Never throws: a marker this release can't use is
     * still a marker, and its context and segment rules then match nothing, while the file's attribute rules,
     * rollouts and flag values keep working.
     */
    public static function fromMarker(mixed $marker): ?self
    {
        if ($marker === null) {
            return null;
        }

        if (is_array($marker) === false) {
            return new self('', '');
        }

        $algorithm = $marker['algorithm'] ?? null;
        $salt = $marker['salt'] ?? null;

        return new self(
            is_string($algorithm) === true ? $algorithm : '',
            is_string($salt) === true ? $salt : '',
        );
    }

    public function getAlgorithm(): string
    {
        return $this->algorithm;
    }

    public function getSalt(): string
    {
        return $this->salt;
    }

    /**
     * Whether this release can hash an identifier the way the file did. False for an algorithm it doesn't know, or a
     * salt that is missing, not a string or empty.
     */
    public function isUsable(): bool
    {
        return $this->algorithm === self::ALGORITHM_SHA256 && $this->salt !== '';
    }

    /**
     * The digest of an identifier: lowercase hex of SHA-256(salt + ":" + identifier). The identifier is hashed as the
     * caller gave it, with no trimming, case folding or normalization.
     */
    public function digest(string $identifier): string
    {
        return hash('sha256', $this->salt . ':' . $identifier);
    }

    /**
     * @return array{algorithm: string, salt: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'algorithm' => $this->algorithm,
            'salt' => $this->salt,
        ];
    }
}
