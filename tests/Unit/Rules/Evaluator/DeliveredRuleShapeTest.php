<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Rules\Evaluator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\Flag;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\Evaluator\ConditionEvaluator;
use Zenmanage\Rules\Evaluator\OperatorEvaluator;
use Zenmanage\Rules\RuleEngine;

/**
 * Evaluates rule criteria in the exact shape the API delivers them in the rules payload.
 */
final class DeliveredRuleShapeTest extends TestCase
{
    private const CONTEXT_VALUES = [
        ['identifier' => 'user-1', 'type' => 'user'],
        ['identifier' => 'user-2', 'type' => 'user'],
        ['identifier' => 'org-1', 'type' => 'organization'],
        ['identifier' => 'any-1', 'type' => null],
    ];

    /**
     * Segment rules arrive expanded into the segment's members. Members added by identifier alone have a null type.
     */
    private const SEGMENT_VALUES = [
        ['identifier' => 'user-1', 'type' => 'user'],
        ['identifier' => 'user-2', 'type' => 'user'],
        ['identifier' => 'lookup-1', 'type' => null],
    ];

    /**
     * @return array<string, array{string, string, string, bool}>
     */
    public static function contextRuleProvider(): array
    {
        return [
            'in: first listed' => ['in', 'user', 'user-1', true],
            'in: later listed' => ['in', 'user', 'user-2', true],
            'in: listed with its own type' => ['in', 'organization', 'org-1', true],
            'in: value without a type matches any type' => ['in', 'device', 'any-1', true],
            'in: not listed' => ['in', 'user', 'user-3', false],
            'in: listed under another type' => ['in', 'organization', 'user-1', false],

            'notin: first listed' => ['notin', 'user', 'user-1', false],
            'notin: later listed' => ['notin', 'user', 'user-2', false],
            'notin: listed with its own type' => ['notin', 'organization', 'org-1', false],
            'notin: value without a type excludes any type' => ['notin', 'device', 'any-1', false],
            'notin: not listed' => ['notin', 'user', 'user-3', true],
            'notin: listed under another type' => ['notin', 'organization', 'user-1', true],

            'equal: later listed' => ['equal', 'user', 'user-2', true],
            'equal: not listed' => ['equal', 'user', 'user-3', false],
            'notequal: first listed' => ['notequal', 'user', 'user-1', false],
            'notequal: later listed' => ['notequal', 'user', 'user-2', false],
            'notequal: not listed' => ['notequal', 'user', 'user-3', true],

            'not_in spelling: listed' => ['not_in', 'user', 'user-1', false],
            'not_equal spelling: listed' => ['not_equal', 'user', 'user-1', false],
        ];
    }

    #[DataProvider('contextRuleProvider')]
    public function test_context_rule(string $comparer, string $type, string $identifier, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->evaluateCriteria('context', null, $comparer, self::CONTEXT_VALUES, Context::single($type, $identifier)),
        );
    }

    /**
     * The shape the web app produces for equal / notequal: a single value.
     *
     * @return array<string, array{string, string, string, bool}>
     */
    public static function singleValueContextRuleProvider(): array
    {
        return [
            'equal: the value' => ['equal', 'user', 'user-1', true],
            'equal: another identifier' => ['equal', 'user', 'user-2', false],
            'notequal: the value' => ['notequal', 'user', 'user-1', false],
            'notequal: another identifier' => ['notequal', 'user', 'user-2', true],
        ];
    }

    #[DataProvider('singleValueContextRuleProvider')]
    public function test_single_value_context_rule(string $comparer, string $type, string $identifier, bool $expected): void
    {
        $values = [['identifier' => 'user-1', 'type' => 'user']];

        $this->assertSame(
            $expected,
            $this->evaluateCriteria('context', null, $comparer, $values, Context::single($type, $identifier)),
        );
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     */
    public static function segmentRuleProvider(): array
    {
        return [
            'in: member' => ['in', 'user', 'user-2', true],
            'in: member without a type' => ['in', 'organization', 'lookup-1', true],
            'in: not a member' => ['in', 'user', 'user-3', false],
            'notin: first member' => ['notin', 'user', 'user-1', false],
            'notin: later member' => ['notin', 'user', 'user-2', false],
            'notin: member without a type' => ['notin', 'organization', 'lookup-1', false],
            'notin: not a member' => ['notin', 'user', 'user-3', true],
            'equal: member' => ['equal', 'user', 'user-2', true],
            'equal: not a member' => ['equal', 'user', 'user-3', false],
            'notequal: first member' => ['notequal', 'user', 'user-1', false],
            'notequal: later member' => ['notequal', 'user', 'user-2', false],
            'notequal: not a member' => ['notequal', 'user', 'user-3', true],
        ];
    }

    #[DataProvider('segmentRuleProvider')]
    public function test_segment_rule(string $comparer, string $type, string $identifier, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->evaluateCriteria('segment', null, $comparer, self::SEGMENT_VALUES, Context::single($type, $identifier)),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function identifierComparerProvider(): array
    {
        $cases = [];

        foreach (['context', 'segment'] as $selector) {
            foreach (['equal', 'notequal', 'in', 'notin'] as $comparer) {
                $cases["{$selector} {$comparer}"] = [$selector, $comparer];
            }
        }

        return $cases;
    }

    #[DataProvider('identifierComparerProvider')]
    public function test_context_without_an_identifier_never_matches(string $selector, string $comparer): void
    {
        $this->assertFalse(
            $this->evaluateCriteria($selector, null, $comparer, self::CONTEXT_VALUES, new Context('user', 'Anonymous')),
        );
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function noValueForTheContextTypeProvider(): array
    {
        return [
            'context equal' => ['context', 'equal', false],
            'context notequal' => ['context', 'notequal', true],
            'context in' => ['context', 'in', false],
            'context notin' => ['context', 'notin', true],
            'context notcontains' => ['context', 'notcontains', false],
            'segment equal' => ['segment', 'equal', false],
            'segment notequal' => ['segment', 'notequal', true],
            'segment in' => ['segment', 'in', false],
            'segment notin' => ['segment', 'notin', true],
            'segment not_in spelling' => ['segment', 'not_in', true],
            'segment notcontains, which segments do not support' => ['segment', 'notcontains', false],
        ];
    }

    #[DataProvider('noValueForTheContextTypeProvider')]
    public function test_rule_with_no_value_for_the_context_type(string $selector, string $comparer, bool $expected): void
    {
        $values = [['identifier' => 'user-1', 'type' => 'user']];

        $this->assertSame(
            $expected,
            $this->evaluateCriteria($selector, null, $comparer, $values, Context::single('organization', 'org-9')),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unreadableMemberListProvider(): iterable
    {
        $lists = [
            'missing' => [],
            'null' => ['values' => null],
            'not a list' => ['values' => 7],
            'number entry' => ['values' => [7]],
            'entry without an identifier' => ['values' => [['id' => 'user-1']]],
            'partly unreadable' => ['values' => [['identifier' => 'user-9', 'type' => 'user'], []]],
        ];

        foreach ($lists as $name => $data) {
            foreach (['equal', 'notequal', 'in', 'notin'] as $comparer) {
                yield "{$comparer}: {$name}" => [$data, $comparer];
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('unreadableMemberListProvider')]
    public function test_segment_without_a_readable_member_list_never_matches(array $data, string $comparer): void
    {
        $condition = Condition::fromArray(['selector' => 'segment', 'comparer' => $comparer] + $data);
        // Loaded rules are written to the cache and read back.
        $cached = json_decode((string) json_encode($condition->jsonSerialize()), true);
        $this->assertIsArray($cached);

        $evaluator = new ConditionEvaluator(new OperatorEvaluator());
        $context = Context::single('user', 'user-1');

        $this->assertFalse($evaluator->evaluate($condition, $context));
        $this->assertFalse($evaluator->evaluate(Condition::fromArray($cached), $context));
    }

    public function test_segment_equal_compares_identifiers_exactly(): void
    {
        $values = [['identifier' => '1000', 'type' => 'user']];

        $this->assertFalse(
            $this->evaluateCriteria('segment', null, 'equal', $values, Context::single('user', '1e3')),
        );
        $this->assertTrue(
            $this->evaluateCriteria('segment', null, 'notequal', $values, Context::single('user', '1e3')),
        );
    }

    /**
     * No values means an empty segment, which every identified context is outside of. A context rule without values
     * has nothing to compare against.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function emptyValuesProvider(): array
    {
        return [
            'context equal' => ['context', 'equal', false],
            'context notequal' => ['context', 'notequal', false],
            'context in' => ['context', 'in', false],
            'context notin' => ['context', 'notin', false],
            'segment equal' => ['segment', 'equal', false],
            'segment notequal' => ['segment', 'notequal', true],
            'segment in' => ['segment', 'in', false],
            'segment notin' => ['segment', 'notin', true],
            'segment not_equal spelling' => ['segment', 'not_equal', true],
            'segment not_in spelling' => ['segment', 'not_in', true],
            'segment notcontains, which segments do not support' => ['segment', 'notcontains', false],
        ];
    }

    #[DataProvider('emptyValuesProvider')]
    public function test_rule_with_empty_values(string $selector, string $comparer, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->evaluateCriteria($selector, null, $comparer, [], Context::single('user', 'user-1')),
        );
    }

    #[DataProvider('identifierComparerProvider')]
    public function test_context_without_an_identifier_is_not_outside_an_empty_segment(
        string $selector,
        string $comparer,
    ): void {
        $this->assertFalse(
            $this->evaluateCriteria($selector, null, $comparer, [], new Context('user', 'Anonymous')),
        );
    }

    /**
     * A null list of values means the attribute is not on the context at all.
     *
     * @return array<string, array{string, list<string>|null, bool}>
     */
    public static function nullComparerProvider(): array
    {
        return [
            'isnull: attribute missing' => ['isnull', null, true],
            'isnull: attribute without values' => ['isnull', [], true],
            'isnull: attribute with a value' => ['isnull', ['pro'], false],
            'isnull: attribute with several values' => ['isnull', ['pro', 'beta'], false],
            'isnull: an empty string is a value' => ['isnull', [''], false],
            'notnull: attribute missing' => ['notnull', null, false],
            'notnull: attribute without values' => ['notnull', [], false],
            'notnull: attribute with a value' => ['notnull', ['pro'], true],
            'notnull: attribute with several values' => ['notnull', ['pro', 'beta'], true],
            'notnull: an empty string is a value' => ['notnull', [''], true],
            'is_null spelling: attribute missing' => ['is_null', null, true],
            'not_null spelling: attribute without values' => ['not_null', [], false],
        ];
    }

    /**
     * @param list<string>|null $attributeValues
     */
    #[DataProvider('nullComparerProvider')]
    public function test_attribute_null_comparer(string $comparer, ?array $attributeValues, bool $expected): void
    {
        $context = Context::single('user', 'user-1');

        if ($attributeValues !== null) {
            $context->addAttribute(new Attribute('plan', $attributeValues));
        }

        $this->assertSame($expected, $this->evaluateCriteria('attribute', 'plan', $comparer, [], $context));
    }

    public function test_attribute_null_comparer_without_a_selector_subtype_never_matches(): void
    {
        $context = Context::single('user', 'user-1');

        $this->assertFalse($this->evaluateCriteria('attribute', null, 'isnull', [], $context));
        $this->assertFalse($this->evaluateCriteria('attribute', null, 'notnull', [], $context));
    }

    public function test_excluded_context_is_not_served_a_notin_rule_value_from_a_payload(): void
    {
        $flag = Flag::fromArray([
            'version' => 'fla_1',
            'type' => 'boolean',
            'key' => 'new-checkout',
            'name' => 'New checkout',
            'target' => ['version' => 'tar_1', 'value' => ['version' => 'val_off', 'value' => ['boolean' => false]]],
            'rules' => [
                [
                    'version' => 'rul_1',
                    'description' => 'Everyone except user-1',
                    'criteria' => [
                        'selector' => 'context',
                        'selector_subtype' => null,
                        'comparer' => 'notin',
                        'values' => [['identifier' => 'user-1', 'type' => 'user']],
                    ],
                    'position' => 1,
                    'value' => ['version' => 'val_on', 'value' => ['boolean' => true]],
                ],
            ],
        ]);
        $engine = new RuleEngine();

        $this->assertSame(['boolean' => false], $engine->evaluate($flag, Context::single('user', 'user-1')));
        $this->assertSame(['boolean' => true], $engine->evaluate($flag, Context::single('user', 'user-2')));
    }

    /**
     * @param list<array{identifier: string, type: string|null}> $values
     */
    private function evaluateCriteria(
        string $selector,
        ?string $selectorSubtype,
        string $comparer,
        array $values,
        Context $context,
    ): bool {
        $condition = Condition::fromArray([
            'selector' => $selector,
            'selector_subtype' => $selectorSubtype,
            'comparer' => $comparer,
            'values' => $values,
        ]);

        return (new ConditionEvaluator(new OperatorEvaluator()))->evaluate($condition, $context);
    }
}
