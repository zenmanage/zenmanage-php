<?php

declare(strict_types=1);

namespace Zenmanage\Rules\Evaluator\Conditions;

use Zenmanage\Flags\Context\Context;
use Zenmanage\Rules\Condition;
use Zenmanage\Rules\IdentifierHash;

interface ConditionEvaluatorInterface
{
    /**
     * Whether this evaluator supports the given selector.
     */
    public function supports(string $selector): bool;

    /**
     * Evaluate the condition against the given context.
     *
     * @param IdentifierHash|null $identifierHash The marker of the rules file when the identifiers that context and
     *                                            segment conditions list are digests, null when they are not
     */
    public function evaluate(Condition $condition, Context $context, ?IdentifierHash $identifierHash = null): bool;
}
