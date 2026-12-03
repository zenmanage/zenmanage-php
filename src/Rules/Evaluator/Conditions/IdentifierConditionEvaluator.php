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
        if ($identifier === null || $identifier === '') {
            return false;
        }

        // An entry without an identifier isn't a target.
        $targets = array_filter(
            $condition->getValues(),
            static fn (ConditionValue $value): bool => $value->getIdentifier() !== '',
        );

        // An empty member list is an empty segment, but a missing or unreadable one matches nothing. A rule that lists
        // contexts and has none matches nothing either.
        $comparable = $this->valuesAreMembers() === true ? $condition->hasReadableValues() : $targets !== [];
        if ($comparable === false) {
            return false;
        }

        [$comparer, $negate] = $this->operatorEvaluator->normalizeOperator($condition->getComparer());

        // Only targets for the context's type take part. A target without a type applies to every type.
        $candidates = array_values(array_map(
            static fn (ConditionValue $value): string => $value->getIdentifier(),
            array_filter(
                $targets,
                static fn (ConditionValue $value): bool => $value->getType() === null
                    || $value->getType() === $context->getType(),
            ),
        ));

        // "equal" and "in" ask whether the context is listed, comparing identifiers exactly. "notequal" and "notin" are
        // the exact opposite, including when no target applies to the context's type.
        if ($comparer === 'equal' || $comparer === 'in') {
            return in_array($identifier, $candidates, true) !== $negate;
        }

        // Every other comparer needs a target that applies, negated or not.
        if ($candidates === []) {
            return false;
        }

        // Match the positive comparer against all targets, then negate the result.
        return $this->matchesAny($comparer, $identifier, $candidates) !== $negate;
    }

    /**
     * Whether the values are the member list of a set the context is either in or outside, which may be empty.
     */
    protected function valuesAreMembers(): bool
    {
        return false;
    }

    /**
     * @param list<string> $candidates
     */
    private function matchesAny(string $comparer, string $identifier, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if ($this->operatorEvaluator->evaluate($comparer, $identifier, $candidate) === true) {
                return true;
            }
        }

        return false;
    }
}
