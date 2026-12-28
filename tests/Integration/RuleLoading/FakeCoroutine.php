<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

/** Stands for Swoole\Coroutine, of which the SDK only asks which coroutine is running. */
final class FakeCoroutine
{
    /** -1 outside of a coroutine, as in Swoole. */
    public static int $current = -1;

    public static function getCid(): int
    {
        return self::$current;
    }
}
