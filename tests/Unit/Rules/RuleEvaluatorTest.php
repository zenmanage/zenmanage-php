<?php

declare(strict_types=1);

namespace Zenmanage\Tests\Unit\Rules;

use PHPUnit\Framework\TestCase;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Flags\Flag;
use Zenmanage\Flags\Target;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\ConditionValue;
use Zenmanage\Rules\Evaluator\ConditionEvaluator;
use Zenmanage\Rules\Evaluator\OperatorEvaluator;
use Zenmanage\Rules\Evaluator\RuleEvaluator;
use Zenmanage\Rules\IdentifierHash;
use Zenmanage\Rules\Rule;
use Zenmanage\Rules\RuleValue;

final class RuleEvaluatorTest extends TestCase
{
    /**
     * @param array<int, Rule> $rules
     */
    private function makeFlagWithRules(array $rules, mixed $targetValue): Flag
    {
        $target = new Target('t', null, null, null, new RuleValue('target-val', $targetValue));

        return new Flag('f', 'boolean', 'key', 'name', $target, $rules);
    }

    public function testReturnsFirstMatchingRuleValueInOrder(): void
    {
        $conditionEvaluator = new ConditionEvaluator(new OperatorEvaluator());
        $evaluator = new RuleEvaluator($conditionEvaluator);

        $ruleOne = new Rule(
            version: 'r1',
            description: 'Not matching',
            criteria: new Condition('segment', null, 'equal', [new ConditionValue('other', 'user')]),
            position: 2,
            value: new RuleValue('v1', ['boolean' => false]),
        );

        $ruleTwo = new Rule(
            version: 'r2',
            description: 'Matches context',
            criteria: new Condition('segment', null, 'equal', [new ConditionValue('user-1', 'user')]),
            position: 1,
            value: new RuleValue('v2', ['boolean' => true]),
        );

        $flag = $this->makeFlagWithRules([$ruleOne, $ruleTwo], ['boolean' => false]);
        $context = Context::single('user', 'user-1');

        $result = $evaluator->evaluate($flag, $context);

        $this->assertSame(['boolean' => true], $result);
    }

    public function testFallsBackToTargetValueWhenNoRulesMatch(): void
    {
        $conditionEvaluator = new ConditionEvaluator(new OperatorEvaluator());
        $evaluator = new RuleEvaluator($conditionEvaluator);

        $rule = new Rule(
            version: 'r1',
            description: 'Will not match',
            criteria: new Condition('segment', null, 'equal', [new ConditionValue('other', 'user')]),
            position: 1,
            value: new RuleValue('v1', ['boolean' => false]),
        );

        $flag = $this->makeFlagWithRules([$rule], ['boolean' => true]);
        $context = Context::single('user', 'user-1');

        $result = $evaluator->evaluate($flag, $context);

        $this->assertSame(['boolean' => true], $result);
    }

    /**
     * @param list<ConditionValue> $values
     */
    private function hashedFlag(string $selector, string $comparer, array $values, ?IdentifierHash $identifierHash): Flag
    {
        $rule = new Rule(
            version: 'r1',
            description: 'Hashed',
            criteria: new Condition($selector, null, $comparer, $values),
            position: 1,
            value: new RuleValue('v1', ['boolean' => true]),
        );
        $target = new Target('t', null, null, null, new RuleValue('target-val', ['boolean' => false]));

        return new Flag('f', 'boolean', 'key', 'name', $target, [$rule], null, $identifierHash);
    }

    public function testAFlagCarriesTheMarkerOfItsFileToTheRules(): void
    {
        $evaluator = new RuleEvaluator(new ConditionEvaluator(new OperatorEvaluator()));
        $hash = new IdentifierHash('sha256', 'salt');
        $listed = [new ConditionValue($hash->digest('user-1'), 'user')];

        foreach (['context', 'segment'] as $selector) {
            $positive = $this->hashedFlag($selector, 'equal', $listed, $hash);
            $negated = $this->hashedFlag($selector, 'notequal', $listed, $hash);

            $this->assertSame(['boolean' => true], $evaluator->evaluate($positive, Context::single('user', 'user-1')));
            $this->assertSame(['boolean' => false], $evaluator->evaluate($positive, Context::single('user', 'user-2')));
            $this->assertSame(['boolean' => false], $evaluator->evaluate($negated, Context::single('user', 'user-1')));
            $this->assertSame(['boolean' => true], $evaluator->evaluate($negated, Context::single('user', 'user-2')));
        }
    }

    public function testAFlagWithoutAMarkerComparesRawIdentifiers(): void
    {
        $evaluator = new RuleEvaluator(new ConditionEvaluator(new OperatorEvaluator()));
        $flag = $this->hashedFlag('context', 'equal', [new ConditionValue('user-1', 'user')], null);

        $this->assertSame(['boolean' => true], $evaluator->evaluate($flag, Context::single('user', 'user-1')));
    }

    public function testAMarkerTheSdkCannotUseMatchesNeitherPositiveNorNegatedRules(): void
    {
        $evaluator = new RuleEvaluator(new ConditionEvaluator(new OperatorEvaluator()));
        $unusable = new IdentifierHash('sha512', 'salt');
        $listed = [new ConditionValue('user-1', 'user')];

        foreach (['context', 'segment'] as $selector) {
            foreach (['equal', 'in', 'notequal', 'notin'] as $comparer) {
                $flag = $this->hashedFlag($selector, $comparer, $listed, $unusable);

                $this->assertSame(['boolean' => false], $evaluator->evaluate($flag, Context::single('user', 'user-1')), "{$selector} {$comparer}");
                $this->assertSame(['boolean' => false], $evaluator->evaluate($flag, Context::single('user', 'user-2')), "{$selector} {$comparer}");
            }
        }
    }
}
