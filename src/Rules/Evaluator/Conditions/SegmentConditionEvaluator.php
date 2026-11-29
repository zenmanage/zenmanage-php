<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator\Conditions;

final class SegmentConditionEvaluator extends IdentifierConditionEvaluator
{
    public function supports(string $selector): bool
    {
        return $selector === 'segment';
    }

    /**
     * A segment rule carries the segment's members. A context is outside a segment that lists nobody of its type,
     * including an empty one.
     */
    protected function valuesAreMembers(): bool
    {
        return true;
    }

    /**
     * Membership compares identifiers exactly, so "equal" is evaluated like "in".
     */
    protected function matchesAny(string $comparer, string $identifier, array $candidates): bool
    {
        return parent::matchesAny($comparer === 'equal' ? 'in' : $comparer, $identifier, $candidates);
    }
}
