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
     * A segment rule carries the segment's members. An identified context is outside a segment that lists nobody of its
     * type, including an empty one.
     */
    protected function valuesAreMembers(): bool
    {
        return true;
    }
}
