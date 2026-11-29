<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator\Conditions;

final class SegmentConditionEvaluator extends IdentifierConditionEvaluator
{
    public function supports(string $selector): bool
    {
        return $selector === 'segment';
    }
}
