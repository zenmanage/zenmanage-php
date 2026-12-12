<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Zenmanage\Api\ApiClient;
use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Zenmanage;

final class UsageReportQueueTest extends TestCase
{
    /** @var list<array{request: RequestInterface, options: array<mixed>}> */
    private array $sent = [];

    protected function tearDown(): void
    {
        // Leave nothing queued for the next test, or for the end of the run
        Zenmanage::flushUsageReports();
        $this->sent = [];
    }

    public function testReportIsNotSentUntilTheQueueIsFlushed(): void
    {
        $client = $this->client([new Response(200)]);

        $client->reportUsage('flag-key');
        $this->assertSame([], $this->paths());

        $client->flushUsageReports();
        $this->assertSame(['/v1/flags/flag-key/usage'], $this->paths());
    }

    public function testEachAttemptTimesOutAfterFiveSeconds(): void
    {
        $client = $this->client([new Response(200)]);

        $client->reportUsage('flag-key');
        $client->flushUsageReports();

        $this->assertSame(5.0, $this->sent[0]['options']['timeout'] ?? null);
    }

    public function testReportsAreSentOnceAndInOrder(): void
    {
        $client = $this->client([new Response(200), new Response(200), new Response(200)]);

        $client->reportUsage('first');
        $client->reportUsage('second');
        $client->reportUsage('first');
        $client->flushUsageReports();
        $client->flushUsageReports();

        $this->assertSame(
            ['/v1/flags/first/usage', '/v1/flags/second/usage', '/v1/flags/first/usage'],
            $this->paths(),
        );
    }

    public function testReportDescribesTheContextAsItWasWhenQueued(): void
    {
        $client = $this->client([new Response(200)]);
        $context = Context::single('user', 'before');

        $client->reportUsage('flag-key', $context);
        $context->addAttribute(new Attribute('added-later', ['value']));
        $client->flushUsageReports();

        $header = $this->sent[0]['request']->getHeaderLine('X-ZEN-CONTEXT');
        $this->assertStringContainsString('before', $header);
        $this->assertStringNotContainsString('added-later', $header);
    }

    public function testStaticFlushSendsTheReportsOfEveryClient(): void
    {
        $first = $this->client([new Response(200)]);
        $second = $this->client([new Response(200)]);

        $first->reportUsage('first');
        $second->reportUsage('second');
        Zenmanage::flushUsageReports();

        $this->assertSame(['/v1/flags/first/usage', '/v1/flags/second/usage'], $this->paths());
    }

    public function testUnavailableApiDropsTheRestOfTheQueue(): void
    {
        $down = new ConnectException('timed out', new Request('POST', 'v1/flags/first/usage'));
        $logger = $this->logger();
        $client = $this->client([$down, $down, $down, new Response(200)], $logger);

        $client->reportUsage('first');
        $client->reportUsage('second');
        $client->flushUsageReports();

        $this->assertSame(array_fill(0, 3, '/v1/flags/first/usage'), $this->paths());
        $this->assertContains('Usage reporting is unavailable, dropping the other queued reports', $logger->warnings);
    }

    public function testServerErrorDropsTheRestOfTheQueue(): void
    {
        $client = $this->client([new Response(503), new Response(503), new Response(503), new Response(200)]);

        $client->reportUsage('first');
        $client->reportUsage('second');
        $client->flushUsageReports();

        $this->assertCount(3, $this->paths());
    }

    public function testRejectedReportDoesNotDropTheOthers(): void
    {
        $client = $this->client([new Response(404), new Response(404), new Response(404), new Response(200)]);

        $client->reportUsage('missing');
        $client->reportUsage('second');
        $client->flushUsageReports();

        $this->assertSame('/v1/flags/second/usage', $this->paths()[3]);
    }

    public function testFlushingNeverThrows(): void
    {
        $client = $this->client([new \RuntimeException('not an HTTP failure'), new Response(200)]);

        $client->reportUsage('first');
        $client->reportUsage('second');
        $client->flushUsageReports();

        $this->assertSame(['/v1/flags/first/usage', '/v1/flags/second/usage'], $this->paths());
    }

    public function testFullQueueDropsNewReportsAndWarnsOnce(): void
    {
        $logger = $this->logger();
        $client = $this->client(array_fill(0, 1001, new Response(200)), $logger);

        for ($call = 0; $call < 1005; $call++) {
            $client->reportUsage('flag-key');
        }

        $client->flushUsageReports();

        $this->assertCount(1000, $this->paths());
        $this->assertSame(['Usage report queue is full, dropping new reports until it is flushed'], $logger->warnings);

        // Room again once flushed
        $client->reportUsage('flag-key');
        $client->flushUsageReports();

        $this->assertCount(1001, $this->paths());
    }

    public function testQueuedReportsAreSentAfterTheApplicationsOwnShutdownFunctions(): void
    {
        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $script = <<<PHP
            <?php
            require {$autoload};

            \$handler = GuzzleHttp\\HandlerStack::create(static function () {
                echo "report sent\\n";

                return GuzzleHttp\\Promise\\Create::promiseFor(new GuzzleHttp\\Psr7\\Response(200));
            });
            \$client = new Zenmanage\\Api\\ApiClient('srv_test', httpClient: new GuzzleHttp\\Client(['handler' => \$handler]));
            \$client->reportUsage('flag-key');

            // Registered after the first report, as an application's error page would be
            register_shutdown_function(static function (): void {
                echo "application shutdown\\n";
            });

            echo "script done\\n";
            PHP;

        $file = tempnam(sys_get_temp_dir(), 'zenmanage-shutdown');
        $this->assertIsString($file);
        file_put_contents($file, $script);

        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file), $output, $status);
        } finally {
            unlink($file);
        }

        $this->assertSame(0, $status);
        $this->assertSame(['script done', 'application shutdown', 'report sent'], $output);
    }

    /**
     * @param list<Response|\Throwable> $responses
     */
    private function client(array $responses, ?LoggerInterface $logger = null): ApiClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request, array $options): void {
            $this->sent[] = ['request' => $request, 'options' => $options];
        }));

        return new ApiClient(
            environmentToken: 'env-token',
            logger: $logger ?? new NullLogger(),
            httpClient: new Client(['handler' => $stack, 'base_uri' => 'https://api.example.com/']),
        );
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        return array_map(static fn (array $sent): string => $sent['request']->getUri()->getPath(), $this->sent);
    }

    /**
     * @return AbstractLogger&object{warnings: list<string>}
     */
    private function logger(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'warning' && str_contains((string) $message, 'queue')) {
                    $this->warnings[] = (string) $message;
                }
            }
        };
    }
}
