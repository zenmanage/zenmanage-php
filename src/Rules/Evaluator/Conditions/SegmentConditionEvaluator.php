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
     * A segment rule carries the segment's members, so no values means an empty segment. The API treats every context
     * as outside it.
     */
    protected function noValuesMeansEmptySet(): bool
    {
        return true;
    }
}
