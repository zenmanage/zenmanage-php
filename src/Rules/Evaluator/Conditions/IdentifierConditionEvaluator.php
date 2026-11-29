<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator\Conditions;

use Zenmanage\Flags\Context\Context;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\ConditionValue;
use Zenmanage\Rules\Evaluator\OperatorEvaluator;

/**
 * Shared evaluation for the selectors that compare the context identifier against a list of identifiers: `context`
 * (the listed contexts) and `segment` (the segment's members).
 */
abstract class IdentifierConditionEvaluator implements ConditionEvaluatorInterface
{
    public function __construct(private readonly OperatorEvaluator $operatorEvaluator)
    {
    }

    public function evaluate(Condition $condition, Context $context): bool
    {
        $identifier = $context->getIdentifier();
        if ($identifier === null) {
            return false;
        }

        [$comparer, $negate] = $this->operatorEvaluator->normalizeOperator($condition->getComparer());

        // Nothing is in an empty segment, so only "notin" and "notequal" match one.
        if ($condition->getValues() === []) {
            return $this->noValuesMeansEmptySet()
                && $negate === true
                && in_array($comparer, ['equal', 'in'], true) === true;
        }

        // Only values for the context's type take part. A value without a type applies to every type.
        $candidates = array_values(array_map(
            static fn (ConditionValue $value): string => $value->getIdentifier(),
            array_filter(
                $condition->getValues(),
                static fn (ConditionValue $value): bool => $value->getType() === null
                    || $value->getType() === $context->getType(),
            ),
        ));

        // With no value for this type there is nothing to compare against, so the rule does not match, negated or not.
        if ($candidates === []) {
            return false;
        }

        // Match the positive comparer against all values, then negate the result: "notin" means the identifier is
        // none of them, not that it differs from at least one.
        return $this->matchesAny($comparer, $identifier, $candidates) !== $negate;
    }

    /**
     * Whether a rule with no values at all describes a set with nothing in it. When it does not, the rule has nothing
     * to compare against and never matches.
     */
    protected function noValuesMeansEmptySet(): bool
    {
        return false;
    }

    /**
     * @param list<string> $candidates
     */
    private function matchesAny(string $comparer, string $identifier, array $candidates): bool
    {
        // "in" takes the whole list. Every other comparer takes one value at a time.
        if ($comparer === 'in') {
            return $this->operatorEvaluator->evaluate($comparer, $identifier, $candidates);
        }

        foreach ($candidates as $candidate) {
            if ($this->operatorEvaluator->evaluate($comparer, $identifier, $candidate) === true) {
                return true;
            }
        }

        return false;
    }
}
