<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Support;

use Closure;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/** Keeps what it is told at warning level or above, and can do something at each entry of any level. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $problems = [];

    /** Runs at each entry, with its message. */
    public ?Closure $during = null;

    public function forgetProblems(): void
    {
        $this->problems = [];
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (in_array($level, [LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE], true) === false) {
            $this->problems[] = (string) $message;
        }

        if ($this->during !== null) {
            ($this->during)((string) $message);
        }
    }
}
