<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Laraplate\SAO\Closure\ClosureContext;
use Laraplate\SAO\Closure\ClosureDecision;
use Laraplate\SAO\Closure\ClosureEvaluator;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Enums\ClosureAction;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Exceptions\ClosureTransitionUnavailableException;
use Laraplate\SAO\Models\ClosureAudit;
use Laraplate\SAO\Models\ClosurePolicy;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\WorkflowTransition;

/**
 * Turns a satisfied closure policy into action. It ties together the three
 * deterministic pieces already built — resolve the context, evaluate the
 * policy, record the audit — and, for a `close` policy, moves the ticket
 * through {@see WorkflowService} so the one path to a status change stays the
 * one path: automation does not write `ticket_status_id` directly.
 *
 * A policy that does not hold does nothing. A `notify_only` policy records
 * nothing here (notification is delivered elsewhere). Only `close` and
 * `propose` leave a `ClosureAudit`.
 */
final class ClosureApplicationService
{
    public function __construct(
        private readonly ClosureContextResolver $contextResolver,
        private readonly ClosureEvaluator $evaluator,
        private readonly ClosureAuditService $audits,
        private readonly WorkflowService $workflow,
    ) {}

    public function apply(
        Ticket $ticket,
        ClosurePolicy $policy,
        ?string $reportingEnvironment = null,
        ?CarbonInterface $now = null,
        ?ClosureContext $context = null,
        ?ClosureAudit $openProposal = null,
    ): ?ClosureAudit {
        $context ??= $this->contextResolver->forTicket($ticket, $reportingEnvironment, $now);
        $decision = $this->evaluator->evaluate($policy, $context);

        if (! $decision->satisfied || $decision->action === ClosureAction::NotifyOnly) {
            return null;
        }

        if ($decision->action === ClosureAction::Propose && $openProposal instanceof ClosureAudit && $this->sameOutcome($openProposal, $decision)) {
            return null;
        }

        if ($decision->action === ClosureAction::Close) {
            $this->closeTicket($ticket);
        }

        return $this->audits->record($ticket, $decision, $reportingEnvironment, $policy);
    }

    /**
     * The contexts of a batch of tickets, resolved once for all the policies of each.
     *
     * @param  Collection<int, Ticket>  $tickets
     * @return array<int, ClosureContext> keyed by ticket id
     */
    public function contextsFor(Collection $tickets, ?string $reportingEnvironment = null, ?CarbonInterface $now = null): array
    {
        return $this->contextResolver->forTickets($tickets, $reportingEnvironment, $now);
    }

    /**
     * Whether a recorded proposal already says what the decision says: the same action and, condition by condition,
     * the same verdict and evidence. The `threshold` evidence key is the clock moved back by a window, so it differs on
     * every run and is not part of the comparison.
     */
    private function sameOutcome(ClosureAudit $proposal, ClosureDecision $decision): bool
    {
        if ($proposal->action !== $decision->action) {
            return false;
        }

        /** @var array<string, array{held: bool, evidence: array<string, mixed>}> $current */
        $current = json_decode((string) json_encode($decision->toEvidence()), true);

        return $this->normalized($this->withoutClock($current)) === $this->normalized($this->withoutClock($proposal->conditions_held));
    }

    /**
     * Sorts the keys of every associative array, at any depth, and leaves lists in their order: a JSON column may
     * hand its keys back in another order than they were written.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function normalized(array $value): array
    {
        $value = array_map(fn (mixed $item): mixed => is_array($item) ? $this->normalized($item) : $item, $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * @param  array<string, array{held: bool, evidence: array<string, mixed>}>  $conditions
     * @return array<string, array{held: bool, evidence: array<string, mixed>}>
     */
    private function withoutClock(array $conditions): array
    {
        foreach ($conditions as $key => $outcome) {
            unset($conditions[$key]['evidence']['threshold']);
        }

        return $conditions;
    }

    /**
     * Move the ticket to a closed status through the only legal path. A closure
     * is a validated fix, so the target is a `closed` category, never `rejected`;
     * and only a permission-free transition is used, since automation holds no
     * user to satisfy a required permission.
     */
    private function closeTicket(Ticket $ticket): void
    {
        $target = $this->workflow->availableTransitions($ticket)
            ->filter(static fn (WorkflowTransition $transition): bool => $transition->required_permission === null)
            ->map(static fn (WorkflowTransition $transition): ?TicketStatus => TicketStatus::query()->find($transition->to_status_id))
            ->first(static fn (?TicketStatus $status): bool => $status?->category === StatusCategory::Closed);

        if (! $target instanceof TicketStatus) {
            throw ClosureTransitionUnavailableException::forTicket($ticket);
        }

        $this->workflow->transition($ticket, $target, ChangeContext::forAutomation('closure'));
    }
}
