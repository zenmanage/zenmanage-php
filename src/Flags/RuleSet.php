<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

use Zenmanage\Rules\IdentifierHash;

/**
 * The flags of one rules file, with the marker they belong to.
 *
 * @internal
 */
final class RuleSet
{
    /**
     * @param array<string, Flag> $flags by their key
     * @param IdentifierHash|null $identifierHash The marker of a file whose context and segment identifiers are
     *                                            digests. Its salt made them, so the two are never apart.
     * @param float|null $askedAt When the API was asked for the file, in Unix seconds. Null for a cache entry that
     *                            doesn't say, which the SDK didn't write.
     */
    public function __construct(
        public readonly array $flags,
        public readonly ?IdentifierHash $identifierHash,
        public readonly ?float $askedAt,
    ) {
    }
}
