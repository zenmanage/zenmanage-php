<?php

declare(strict_types=1);

namespace Zenmanage\Flags;

/**
 * Remembers which warnings have been logged, so one that is true of every evaluation is logged once. A manager and the
 * managers cloned from it share one, because a clone copies the handle.
 *
 * @internal
 */
final class WarningLedger
{
    /** @var array<string, true> */
    private array $logged = [];

    /**
     * Whether this is the first time $key is asked about. It is true once, and false after that.
     */
    public function isFirst(string $key): bool
    {
        if (isset($this->logged[$key]) === true) {
            return false;
        }

        $this->logged[$key] = true;

        return true;
    }
}
