<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator\Conditions;

use Zenmanage\Flags\Context\Attribute;
use Zenmanage\Flags\Context\Context;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\ConditionValue;
use Zenmanage\Rules\Evaluator\OperatorEvaluator;
use Zenmanage\Rules\IdentifierHash;

final class AttributeConditionEvaluator implements ConditionEvaluatorInterface
{
    /**
     * The comparers whose negated forms ("notequal", "notin", …) match when the attribute is missing.
     */
    private const NEGATABLE_COMPARERS = ['equal', 'in', 'contains', 'startswith', 'endswith', 'regex'];

    public function __construct(private readonly OperatorEvaluator $operatorEvaluator)
    {
    }

    public function supports(string $selector): bool
    {
        return $selector === 'attribute';
    }

    public function evaluate(Condition $condition, Context $context, ?IdentifierHash $identifierHash = null): bool
    {
        $comparer = $condition->getComparer();
        $selectorSubtype = $condition->getSelectorSubtype();
        $conditionValues = $condition->getValues();

        if ($selectorSubtype === null) {
            return false;
        }

        $attribute = $context->getAttribute($selectorSubtype);

        // isnull / notnull ask whether the attribute has a value at all. The API sends no condition values with them,
        // and a missing attribute counts as null, so they are decided before any value is compared.
        [$baseComparer, $negate] = $this->operatorEvaluator->normalizeOperator($comparer);
        if ($baseComparer === 'isnull') {
            return $this->evaluateNullComparer($attribute, $negate);
        }

        // With no condition values there is nothing to compare: only a negated comparer on a present attribute matches,
        // and "notin" also needs the attribute to have a value.
        if ($conditionValues === []) {
            return $negate === true
                && $attribute !== null
                && ($baseComparer !== 'in' || $attribute->getValues() !== []);
        }

        // Negating a comparer this release doesn't know must not turn a missing attribute into a match.
        if ($attribute === null && in_array($baseComparer, self::NEGATABLE_COMPARERS, true) === false) {
            return false;
        }

        $expectedValues = array_values(array_map(
            static fn (ConditionValue $value): string => $value->getIdentifier(),
            $conditionValues,
        ));

        // Match the positive comparer against all values, then negate the result: "notin" and "notcontains" mean that
        // no attribute value matches, which includes there being no attribute value at all.
        return $this->matchesAny($baseComparer, $attribute?->getValues() ?? [], $expectedValues) !== $negate;
    }

    /**
     * @param array<string> $attributeValues
     * @param list<string> $expectedValues
     */
    private function matchesAny(string $comparer, array $attributeValues, array $expectedValues): bool
    {
        // "in" takes the whole list. Every other comparer takes one value at a time.
        $operands = $comparer === 'in' ? [$expectedValues] : $expectedValues;

        foreach ($attributeValues as $attributeValue) {
            foreach ($operands as $operand) {
                if ($this->operatorEvaluator->evaluate($comparer, $attributeValue, $operand) === true) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * "isnull" holds when the attribute is missing or every one of its values is null. "notnull" holds when it has at
     * least one value and none is null. An empty string is a value. This matches the API.
     */
    private function evaluateNullComparer(?Attribute $attribute, bool $negate): bool
    {
        $values = $attribute?->getValues() ?? [];
        $nullValues = array_filter(
            $values,
            fn ($value): bool => $this->operatorEvaluator->evaluate('isnull', $value, null),
        );

        if ($negate === true) {
            return $values !== [] && $nullValues === [];
        }

        return count($nullValues) === count($values);
    }
}
