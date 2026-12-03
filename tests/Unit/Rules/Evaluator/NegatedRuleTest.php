<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Rules\Evaluator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\Evaluator\ConditionEvaluator;
use Zenmanage\Rules\Evaluator\OperatorEvaluator;

/**
 * A negated rule is the exact opposite of its positive form, whenever there is something to compare.
 */
final class NegatedRuleTest extends TestCase
{
    private const ALICE = [['identifier' => 'alice', 'type' => 'user']];

    private const NEGATED = [
        'notequal',
        'notin',
        'notcontains',
        'notstartswith',
        'notendswith',
        'notregex',
        'not_equal',
        'not_in',
        'not_contains',
        'not_starts_with',
        'not_ends_with',
        'not_regex',
    ];

    private const POSITIVE = ['equal', 'in', 'contains', 'startswith', 'endswith', 'regex', 'starts_with', 'ends_with'];

    /**
     * @return array<string, array{string, list<string>, bool}>
     */
    public static function severalAttributeValuesProvider(): array
    {
        return [
            'in [staff]' => ['in', ['staff'], true],
            'notin [staff]' => ['notin', ['staff'], false],
            'notin [ops]' => ['notin', ['ops'], true],
            'notin [ops, beta]' => ['notin', ['ops', 'beta'], false],
            'not_in [staff]' => ['not_in', ['staff'], false],
            'equal staff' => ['equal', ['staff'], true],
            'equal beta' => ['equal', ['beta'], true],
            'notequal beta' => ['notequal', ['beta'], false],
            'notequal ops' => ['notequal', ['ops'], true],
            'notcontains bet' => ['notcontains', ['bet'], false],
        ];
    }

    /**
     * @param list<string> $values
     */
    #[DataProvider('severalAttributeValuesProvider')]
    public function test_negated_attribute_rule_matches_only_when_no_attribute_value_does(
        string $comparer,
        array $values,
        bool $expected,
    ): void {
        $this->assertSame($expected, $this->attributeRule($comparer, $values, $this->withGroups(['staff', 'beta'])));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function comparerProvider(): iterable
    {
        foreach (self::NEGATED as $comparer) {
            yield $comparer => [$comparer, true];
        }

        foreach (self::POSITIVE as $comparer) {
            yield $comparer => [$comparer, false];
        }
    }

    #[DataProvider('comparerProvider')]
    public function test_missing_or_empty_attribute_matches_only_negated_comparers(string $comparer, bool $expected): void
    {
        $values = ['/staff/'];

        $this->assertSame($expected, $this->attributeRule($comparer, $values, Context::single('user', 'user-1')));
        $this->assertSame($expected, $this->attributeRule($comparer, $values, $this->withGroups([])));
    }

    public function test_missing_attribute_is_null(): void
    {
        $context = Context::single('user', 'user-1');

        $this->assertTrue($this->attributeRule('isnull', [], $context));
        $this->assertFalse($this->attributeRule('notnull', [], $context));
    }

    /**
     * "notgt" and unknown comparers are not among the negated comparers that match a missing attribute.
     */
    public function test_missing_attribute_does_not_match_other_negated_comparers(): void
    {
        $context = Context::single('user', 'user-1');

        foreach (['notgt', 'notgte', 'notlt', 'notlte', 'notmystery'] as $comparer) {
            $this->assertFalse($this->attributeRule($comparer, ['1'], $context), $comparer);
        }
    }

    /**
     * With no rule values there is nothing to compare.
     *
     * @return array<string, array{string, bool, bool, bool}>
     */
    public static function noRuleValuesProvider(): array
    {
        return [
            'equal' => ['equal', false, false, false],
            'in' => ['in', false, false, false],
            'contains' => ['contains', false, false, false],
            'notequal' => ['notequal', true, false, true],
            'notin' => ['notin', true, false, false],
            'notcontains' => ['notcontains', true, false, true],
        ];
    }

    #[DataProvider('noRuleValuesProvider')]
    public function test_attribute_rule_without_rule_values(string $comparer, bool $present, bool $missing, bool $empty): void
    {
        $this->assertSame($present, $this->attributeRule($comparer, [], $this->withGroups(['staff'])));
        $this->assertSame($missing, $this->attributeRule($comparer, [], Context::single('user', 'user-1')));
        $this->assertSame($empty, $this->attributeRule($comparer, [], $this->withGroups([])));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function oneUserTargetProvider(): array
    {
        return [
            'user alice' => ['user', 'alice', true],
            'user bob' => ['user', 'bob', false],
            'organization acme' => ['organization', 'acme', false],
            'organization alice' => ['organization', 'alice', false],
        ];
    }

    #[DataProvider('oneUserTargetProvider')]
    public function test_negated_context_rule_is_the_exact_opposite(string $type, string $identifier, bool $listed): void
    {
        $context = Context::single($type, $identifier);

        foreach (['in', 'equal'] as $comparer) {
            $this->assertSame($listed, $this->identifierRule('context', $comparer, self::ALICE, $context), $comparer);
        }

        foreach (['notin', 'notequal', 'not_in', 'not_equal'] as $comparer) {
            $this->assertSame(!$listed, $this->identifierRule('context', $comparer, self::ALICE, $context), $comparer);
        }
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function noIdentifierProvider(): array
    {
        return [
            'context, null identifier' => ['context', null],
            'context, empty identifier' => ['context', ''],
            'segment, null identifier' => ['segment', null],
            'segment, empty identifier' => ['segment', ''],
        ];
    }

    #[DataProvider('noIdentifierProvider')]
    public function test_context_without_an_identifier_matches_no_context_or_segment_rule(
        string $selector,
        ?string $identifier,
    ): void {
        $context = new Context('user', 'Anonymous', $identifier);

        foreach ([...self::NEGATED, 'equal', 'in', 'contains'] as $comparer) {
            $this->assertFalse($this->identifierRule($selector, $comparer, self::ALICE, $context), $comparer);
            $this->assertFalse($this->identifierRule($selector, $comparer, [], $context), $comparer);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function noTargetProvider(): array
    {
        return [
            'missing' => [[]],
            'null' => [['values' => null]],
            'empty' => [['values' => []]],
            'not a list' => [['values' => 7]],
            'a single object' => [['values' => ['identifier' => 'alice', 'type' => 'user']]],
            'number entry' => [['values' => [7]]],
            'entry without an identifier' => [['values' => [['id' => 'alice']]]],
            'entry with an empty identifier' => [['values' => [['identifier' => '', 'type' => 'user']]]],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('noTargetProvider')]
    public function test_context_rule_without_a_target_matches_nothing(array $data): void
    {
        foreach ([...self::NEGATED, 'equal', 'in', 'contains'] as $comparer) {
            $this->assertFalse($this->evaluate(
                ['selector' => 'context', 'comparer' => $comparer] + $data,
                Context::single('user', 'alice'),
            ), $comparer);
        }
    }

    public function test_segment_with_a_single_object_instead_of_a_member_list_matches_nothing(): void
    {
        foreach (['equal', 'in', 'notequal', 'notin'] as $comparer) {
            $this->assertFalse($this->evaluate(
                ['selector' => 'segment', 'comparer' => $comparer, 'values' => ['identifier' => 'bob', 'type' => 'user']],
                Context::single('user', 'alice'),
            ), $comparer);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function identifierSelectorProvider(): array
    {
        return ['context' => ['context'], 'segment' => ['segment']];
    }

    #[DataProvider('identifierSelectorProvider')]
    public function test_target_given_as_a_plain_string_has_no_type(string $selector): void
    {
        $alice = Context::single('user', 'alice');
        $bob = Context::single('user', 'bob');

        $this->assertTrue($this->identifierRule($selector, 'in', ['alice'], $alice));
        $this->assertFalse($this->identifierRule($selector, 'notin', ['alice'], $alice));
        $this->assertFalse($this->identifierRule($selector, 'in', ['alice'], $bob));
        $this->assertTrue($this->identifierRule($selector, 'notin', ['alice'], $bob));
    }

    #[DataProvider('identifierSelectorProvider')]
    public function test_identifiers_are_compared_exactly(string $selector): void
    {
        $values = [['identifier' => '1000', 'type' => 'user']];
        $context = Context::single('user', '1e3');

        $this->assertFalse($this->identifierRule($selector, 'equal', $values, $context));
        $this->assertTrue($this->identifierRule($selector, 'notequal', $values, $context));
    }

    public function test_negated_context_rule_never_matches_a_listed_context(): void
    {
        $values = [['identifier' => 'alice', 'type' => 'user'], ['identifier' => 'bob', 'type' => 'user']];

        foreach (['notin', 'notequal'] as $comparer) {
            foreach (['alice' => false, 'bob' => false, 'carol' => true] as $identifier => $expected) {
                $context = Context::single('user', $identifier);

                $this->assertSame($expected, $this->identifierRule('context', $comparer, $values, $context), $comparer);
            }
        }
    }

    public function test_other_context_comparers_need_an_applicable_target(): void
    {
        foreach (['contains', 'startswith', 'endswith', 'notcontains', 'notstartswith', 'notendswith', 'notregex'] as $comparer) {
            $this->assertFalse(
                $this->identifierRule('context', $comparer, self::ALICE, Context::single('organization', 'acme')),
                $comparer,
            );
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function partlyUnreadableProvider(): iterable
    {
        $contextTargets = [['identifier' => 'alice', 'type' => 'user'], [], 7];
        $attributeValues = ['staff', 7, null];

        foreach (['equal', 'in', 'notequal', 'notin', 'notcontains'] as $comparer) {
            yield "context {$comparer}" => [['selector' => 'context', 'comparer' => $comparer, 'values' => $contextTargets]];
            yield "segment {$comparer}" => [['selector' => 'segment', 'comparer' => $comparer, 'values' => $contextTargets]];
            yield "attribute {$comparer}" => [
                ['selector' => 'attribute', 'selector_subtype' => 'groups', 'comparer' => $comparer, 'values' => $attributeValues],
            ];
        }
    }

    /**
     * @param array<string, mixed> $criteria
     */
    #[DataProvider('partlyUnreadableProvider')]
    public function test_a_partly_unreadable_condition_evaluates_the_same_after_caching(array $criteria): void
    {
        $loaded = Condition::fromArray($criteria);
        $cached = $this->throughCache($loaded);
        $cachedTwice = $this->throughCache($cached);
        $evaluator = new ConditionEvaluator(new OperatorEvaluator());

        $contexts = [
            Context::single('user', 'alice'),
            Context::single('user', 'bob'),
            Context::single('organization', 'acme'),
            $this->withGroups(['staff']),
            $this->withGroups(['ops']),
        ];

        foreach ($contexts as $context) {
            $expected = $evaluator->evaluate($loaded, $context);

            $this->assertSame($expected, $evaluator->evaluate($cached, $context));
            $this->assertSame($expected, $evaluator->evaluate($cachedTwice, $context));
        }
    }

    private function throughCache(Condition $condition): Condition
    {
        $data = json_decode((string) json_encode($condition), true);
        $this->assertIsArray($data);

        return Condition::fromArray($data);
    }

    /**
     * @param list<string> $groups
     */
    private function withGroups(array $groups): Context
    {
        return Context::single('user', 'user-1')->addAttribute(new Attribute('groups', $groups));
    }

    /**
     * @param list<string> $values
     */
    private function attributeRule(string $comparer, array $values, Context $context): bool
    {
        return $this->evaluate(
            ['selector' => 'attribute', 'selector_subtype' => 'groups', 'comparer' => $comparer, 'values' => $values],
            $context,
        );
    }

    /**
     * @param list<string|array{identifier: string, type: string|null}> $values
     */
    private function identifierRule(string $selector, string $comparer, array $values, Context $context): bool
    {
        return $this->evaluate(['selector' => $selector, 'comparer' => $comparer, 'values' => $values], $context);
    }

    /**
     * @param array<string, mixed> $criteria
     */
    private function evaluate(array $criteria, Context $context): bool
    {
        return (new ConditionEvaluator(new OperatorEvaluator()))->evaluate(Condition::fromArray($criteria), $context);
    }
}
