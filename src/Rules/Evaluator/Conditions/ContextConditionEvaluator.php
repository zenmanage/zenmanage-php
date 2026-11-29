<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator\Conditions;

final class ContextConditionEvaluator extends IdentifierConditionEvaluator
{
    public function supports(string $selector): bool
    {
        return $selector === 'context';
    }
}
