<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Flags;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Api\ApiClientInterface;
use Zenmanage\Api\Response\RulesResponse;
use Zenmanage\Cache\InMemoryCache;
use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\DefaultsCollection;
use Zenmanage\Flags\Flag;
use Zenmanage\Flags\FlagManager;
use Zenmanage\Rules\RuleEngine;

/**
 * A flag from all() reports usage once, when its value is first read.
 */
final class FlagManagerLazyUsageTest extends TestCase
{
    /** @var list<array{string, Context|null, mixed}> */
    private array $reports = [];

    private function manager(bool $rulesLoad = true, ?\Throwable $reportError = null): FlagManager
    {
        $client = $this->createStub(ApiClientInterface::class);

        if ($rulesLoad === true) {
            $client->method('getRules')->willReturn(RulesResponse::fromArray(['version' => '1', 'flags' => [
                $this->flagData('text', ['string' => 'hello']),
                $this->flagData('switch', ['boolean' => true]),
            ]]));
        } else {
            $client->method('getRules')->willThrowException(new \RuntimeException('down'));
        }

        $client->method('reportUsage')->willReturnCallback(
            function (string $key, ?Context $context = null, mixed $default = null) use ($reportError): void {
                $this->reports[] = [$key, $context, $default];

                if ($reportError !== null) {
                    throw $reportError;
                }
            }
        );

        return new FlagManager($client, new InMemoryCache(), new RuleEngine(), 60);
    }

    /**
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function flagData(string $key, array $value): array
    {
        return [
            'version' => '1',
            'type' => array_key_first($value),
            'key' => $key,
            'name' => $key,
            'target' => ['value' => ['value' => $value]],
            'rules' => [],
        ];
    }

    private function flagFromAll(FlagManager $manager, string $key = 'text'): Flag
    {
        foreach ($manager->all() as $flag) {
            if ($flag->getKey() === $key) {
                return $flag;
            }
        }

        self::fail("No flag {$key}");
    }

    /**
     * @return iterable<string, array{\Closure(Flag): mixed}>
     */
    public static function reads(): iterable
    {
        yield 'isEnabled' => [static fn (Flag $flag): bool => $flag->isEnabled()];
        yield 'asBool' => [static fn (Flag $flag): bool => $flag->asBool()];
        yield 'asString' => [static fn (Flag $flag): string => $flag->asString()];
        yield 'asNumber' => [static fn (Flag $flag): int|float => $flag->asNumber()];
        yield 'asJson' => [static fn (Flag $flag): array => $flag->asJson()];
        yield 'getValue' => [static fn (Flag $flag): mixed => $flag->getValue()];
    }

    /**
     * @param \Closure(Flag): mixed $read
     */
    #[DataProvider('reads')]
    public function testEachWayToReadTheValueReportsOnce(\Closure $read): void
    {
        $flag = $this->flagFromAll($this->manager());

        $read($flag);
        $read($flag);
        $flag->asString();

        self::assertSame([['text', null, null]], $this->reports);
    }

    public function testNothingElseReports(): void
    {
        $manager = $this->manager();
        $first = $this->flagFromAll($manager);
        $second = $this->flagFromAll($manager);

        self::assertEquals($first, $second);
        self::assertSame('text', (string) $first);
        self::assertSame(json_encode($first), json_encode($second));
        self::assertSame(['text', 'string', '1'], [$first->getName(), $first->getType(), $first->getVersion()]);
        self::assertSame(['string' => 'hello'], $first->getTarget()->getValue()->getValue());
        self::assertSame([], $first->getRules());
        self::assertNull($first->getRollout());

        self::assertSame([], $this->reports);
    }

    public function testClonesShareTheReportAndEachCallToAllStartsOver(): void
    {
        $manager = $this->manager();
        $flag = $this->flagFromAll($manager);

        (clone $flag)->asString();
        $flag->asString();
        self::assertCount(1, $this->reports);

        $this->flagFromAll($manager)->asString();
        self::assertCount(2, $this->reports);
    }

    public function testEachFlagOfOneCallReportsOnItsOwn(): void
    {
        foreach ($this->manager()->all() as $flag) {
            $flag->getValue();
        }

        self::assertSame(['text', 'switch'], array_column($this->reports, 0));
    }

    public function testAFlagCanBeSerializedWithoutReporting(): void
    {
        // A flag that held its report would throw here, as a Closure can't be serialized
        self::assertStringContainsString('hello', serialize($this->flagFromAll($this->manager())));
        self::assertSame([], $this->reports);
    }

    public function testTheReportIsTheOneSingleSends(): void
    {
        $context = new Context('user', null, 'u-1');
        $defaults = DefaultsCollection::fromArray(['text' => 'fallback']);
        $manager = $this->manager()->withContext($context)->withDefaults($defaults);

        $flag = $this->flagFromAll($manager);
        $manager->single('text')->asString();
        $defaults->set('text', 'changed later');
        $context->addAttribute(new Attribute('plan', ['pro']));
        $flag->asString();

        $contextThen = new Context('user', null, 'u-1');
        self::assertEquals(['text', $contextThen, 'fallback'], $this->reports[1]);
    }

    public function testFlagsFromTheDefaultsReport(): void
    {
        $manager = $this->manager(rulesLoad: false)->withDefaults(DefaultsCollection::fromArray(['limit' => 5]));

        self::assertSame(5, $this->flagFromAll($manager, 'limit')->asNumber());
        self::assertSame([['limit', null, 5]], $this->reports);
    }

    public function testAReportThatThrowsDoesNotFailTheRead(): void
    {
        $flag = $this->flagFromAll($this->manager(reportError: new \RuntimeException('no')));

        self::assertSame(['hello', 'hello'], [$flag->asString(), $flag->asString()]);
        self::assertCount(1, $this->reports);
    }
}
