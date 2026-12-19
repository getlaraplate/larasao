<?php

declare(strict_types=1);

namespace Laraplate\SAO\Closure\Conditions;

use Laraplate\SAO\Closure\ClosureCondition;
use Laraplate\SAO\Closure\ClosureConditionResult;
use Laraplate\SAO\Closure\ClosureContext;

/**
 * Holds when a merged pull request is linked to the ticket.
 */
final class PullRequestMergedCondition implements ClosureCondition
{
    public function key(): string
    {
        return 'pull_request_merged';
    }

    public function evaluate(ClosureContext $context): ClosureConditionResult
    {
        $evidence = ['pull_request_merged' => $context->pull_request_merged];

        return new ClosureConditionResult($context->pull_request_merged, $evidence);
    }
}
