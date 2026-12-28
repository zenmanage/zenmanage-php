<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Integration\RuleLoading;

use Zenmanage\Cache\FileSystemCache;
use Zenmanage\Tests\Support\Clock;

/**
 * Real processes that use one cache directory at the same moment, while the API fails half of the time. It takes a few
 * seconds, since they go by the real clock.
 */
final class ManyProcessesTest extends RuleLoadingTestCase
{
    private const PROCESSES = 8;
    private const TTL = 1;

    /** For what a slow machine adds to the TTL. */
    private const MARGIN = 1.5;

    public function testNoneIsServedADefaultAndAllGetTheNewestRulesInTheEnd(): void
    {
        Clock::restart();
        $directory = $this->directory();
        $this->manager(new FileSystemCache($directory), self::TTL)->refreshRules();
        $apiFile = $directory . '/api.txt';
        $publish = static function (int $number, string $works) use ($apiFile): void {
            file_put_contents("{$apiFile}.new", "{$number} {$works}");
            rename("{$apiFile}.new", $apiFile);
        };
        $publish(2, 'no');
        $recovery = microtime(true) + 1.5;
        $environment = [
            'TEST_DIRECTORY' => $directory,
            'TEST_API_FILE' => $apiFile,
            'TEST_TTL' => (string) self::TTL,
            'TEST_END' => (string) ($recovery + self::TTL + self::MARGIN + 0.5),
        ];
        $processes = [];

        for ($count = 0; $count < self::PROCESSES; $count++) {
            // False positive: the command is PHP itself with a script of this test, and no shell parses it.
            // nosemgrep: php.lang.security.exec-use.exec-use, php_exec_rule-exec-use
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/process.php'],
                [1 => ['file', "{$directory}/served-{$count}.txt", 'w'], 2 => ['file', "{$directory}/errors.txt", 'a']],
                $pipes,
                env_vars: $environment + getenv(),
            );
            $this->assertIsResource($process);
            $processes[] = $process;
        }

        for ($number = 3; microtime(true) < $recovery; $number++) {
            $publish($number, 'no');
            usleep(20_000);
        }

        $publish($number, 'yes');
        $recovery = microtime(true);
        $newestFrom = $recovery + self::TTL + self::MARGIN;
        $servedInTheEnd = 0;

        foreach ($processes as $process) {
            $this->assertSame(0, proc_close($process), (string) file_get_contents("{$directory}/errors.txt"));
        }

        foreach (array_keys($processes) as $count) {
            $served = trim((string) file_get_contents("{$directory}/served-{$count}.txt"));

            foreach (explode(PHP_EOL, $served) as $line) {
                [$time, $color] = explode(' ', $line);
                $this->assertNotSame('default', $color);

                if ((float) $time > $newestFrom) {
                    $this->assertSame((string) $number, $color, 'Old rules ' . ((float) $time - $recovery) . ' s after the API recovered');
                    $servedInTheEnd++;
                }
            }
        }

        $this->assertGreaterThan(0, $servedInTheEnd);
        $this->assertStringEqualsFile("{$directory}/errors.txt", '');
    }
}
