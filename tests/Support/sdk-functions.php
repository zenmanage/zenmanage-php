<?php

/*
 * PHP functions the SDK calls, in the namespaces it calls them from, so PHP finds these before its own. They do what
 * PHP's do until a test stops the clock or has a rename fail. PHP looks a function up on its first call, so the
 * bootstrap file loads these before any test runs.
 */

declare(strict_types=1);

namespace Zenmanage\Flags {
    use Zenmanage\Tests\Support\Clock;

    function hrtime(bool $asNumber = false): int
    {
        \assert($asNumber === true);

        return (int) (Clock::monotonic() * 1e9);
    }

    function microtime(bool $asFloat = false): float
    {
        \assert($asFloat === true);

        return Clock::wall();
    }
}

namespace Zenmanage\Cache {
    use Zenmanage\Tests\Support\Clock;
    use Zenmanage\Tests\Support\Files;

    function time(): int
    {
        return (int) Clock::wall();
    }

    function rename(string $from, string $to): bool
    {
        return Files::$renameFails === false && \rename($from, $to);
    }

    function mkdir(string $directory, int $permissions = 0777, bool $recursive = false): bool
    {
        if (Files::$createdByAnotherProcess !== null) {
            \mkdir(Files::$createdByAnotherProcess);
            Files::$createdByAnotherProcess = null;
            trigger_error('mkdir(): File exists', E_USER_WARNING);

            return false;
        }

        return \mkdir($directory, $permissions, $recursive);
    }

    function file_put_contents(string $file, string $content, int $flags = 0): int|false
    {
        clearstatcache();
        Files::$permissionsBeforeContent = file_exists($file) === true ? fileperms($file) & 0777 : null;

        if (Files::$diskIsFull === true) {
            \file_put_contents($file, substr($content, 0, 10), $flags);

            return false;
        }

        return \file_put_contents($file, $content, $flags);
    }
}
