<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Rules;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Rules\RuleValue;

final class RuleValueTest extends TestCase
{
    public function testFromArrayAndJsonSerialize(): void
    {
        $value = RuleValue::fromArray([
            'version' => 'rv1',
            'value' => ['boolean' => true],
        ]);

        $this->assertSame('rv1', $value->getVersion());
        $this->assertSame(['boolean' => true], $value->getValue());
        $this->assertSame([
            'version' => 'rv1',
            'value' => ['boolean' => true],
        ], $value->jsonSerialize());
    }

    public function testDefaultsWhenFieldsMissing(): void
    {
        $value = RuleValue::fromArray([]);

        $this->assertSame('', $value->getVersion());
        $this->assertNull($value->getValue());
    }

    public function testHasContentIsFalseOnlyForNothingAtAll(): void
    {
        $this->assertFalse((new RuleValue('v', null))->hasContent());
        $this->assertFalse((new RuleValue('v', []))->hasContent());
        $this->assertTrue((new RuleValue('v', ['duration' => 'PT5S']))->hasContent());
        $this->assertTrue((new RuleValue('v', ['boolean' => false]))->hasContent());
        $this->assertTrue((new RuleValue('v', ['json' => []]))->hasContent());
    }

    /**
     * @return array<string, array{string, mixed, bool}>
     */
    public static function readability(): array
    {
        return [
            'boolean' => ['boolean', ['boolean' => false], true],
            'string' => ['string', ['string' => ''], true],
            'int number' => ['number', ['number' => 0], true],
            'float number' => ['number', ['number' => 1.5], true],
            'json object' => ['json', ['json' => ['a' => 1]], true],
            'json list' => ['json', ['json' => []], true],
            'unknown wrapper' => ['string', ['duration' => 'PT5S'], false],
            'another type' => ['string', ['boolean' => true], false],
            'wrong shape' => ['string', ['string' => ['a' => 1]], false],
            'numeric string as number' => ['number', ['number' => '5'], false],
            'bare scalar as json' => ['json', ['json' => 5], false],
            'null under its key' => ['boolean', ['boolean' => null], false],
            'not a wrapper' => ['string', 'x', false],
            'nothing' => ['string', null, false],
            'unknown flag type' => ['duration', ['duration' => 'PT5S'], false],
        ];
    }

    #[DataProvider('readability')]
    public function testIsReadableAs(string $type, mixed $value, bool $expected): void
    {
        $this->assertSame($expected, (new RuleValue('v', $value))->isReadableAs($type));
    }
}
