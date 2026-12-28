<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

/**
 * The time as the SDK sees it, for tests that stop the clock. sdk-functions.php reads it. It is the real time until
 * a test stops it.
 */
final class Clock
{
    /** The wall clock in Unix seconds, or null for the real one. */
    private static ?float $wall = null;

    /** The monotonic clock in seconds. */
    private static float $monotonic = 0.0;

    public static function stop(): void
    {
        self::$wall = 1_800_000_000.25;
        self::$monotonic = 5_000.0;
    }

    public static function restart(): void
    {
        self::$wall = null;
    }

    /** Time passes, on both clocks. */
    public static function advance(float $seconds): void
    {
        self::$wall += $seconds;
        self::$monotonic += $seconds;
    }

    /** Somebody sets the wall clock. No time passes. */
    public static function setWallClock(float $seconds): void
    {
        self::$wall += $seconds;
    }

    public static function wall(): float
    {
        return self::$wall ?? \microtime(true);
    }

    public static function monotonic(): float
    {
        return self::$wall === null ? (float) \hrtime(true) / 1e9 : self::$monotonic;
    }
}
