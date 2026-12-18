<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator;

use Zenmanage\Flags\Context\Context;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\Evaluator\Conditions\AttributeConditionEvaluator;
use Zenmanage\Rules\Evaluator\Conditions\ConditionEvaluatorInterface;
use Zenmanage\Rules\Evaluator\Conditions\ContextConditionEvaluator;
use Zenmanage\Rules\Evaluator\Conditions\SegmentConditionEvaluator;
use Zenmanage\Rules\IdentifierHash;

/**
 * Evaluates conditions against a context.
 */
final class ConditionEvaluator
{
    /** @var ConditionEvaluatorInterface[] */
    private array $evaluators;

    public function __construct(private readonly OperatorEvaluator $operatorEvaluator)
    {
        // Default registry of condition evaluators
        $this->evaluators = [
            new SegmentConditionEvaluator($this->operatorEvaluator),
            new ContextConditionEvaluator($this->operatorEvaluator),
            new AttributeConditionEvaluator($this->operatorEvaluator),
        ];
    }

    /**
     * Evaluate a condition against the given context.
     */
    public function evaluate(Condition $condition, Context $context, ?IdentifierHash $identifierHash = null): bool
    {
        $selector = $condition->getSelector();

        // A comparer added after this release never matches. Checked before any evaluator negates a result, because
        // the opposite of a comparer that can't be applied would match everyone.
        if ($this->operatorEvaluator->supports($condition->getComparer()) === false) {
            return false;
        }

        foreach ($this->evaluators as $evaluator) {
            if ($evaluator->supports($selector)) {
                return $evaluator->evaluate($condition, $context, $identifierHash);
            }
        }

        // Unknown selector
        return false;
    }
}
