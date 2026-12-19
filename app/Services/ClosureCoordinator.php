<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Laraplate\SAO\Enums\ClosureAction;
use Laraplate\SAO\Models\ClosureAudit;
use Laraplate\SAO\Models\ClosurePolicy;
use Laraplate\SAO\Models\Ticket;

/**
 * Runs a ticket's active closure policies, gating whether a satisfied policy may
 * actually close the ticket by the module's auto-close setting.
 *
 * By default (`sao.closure.auto_close.enabled` off) every `close` policy is
 * downgraded to `propose`: the evidence is evaluated and a proposal is recorded,
 * but the ticket is never moved. With the setting on, a satisfied `close` policy
 * closes the ticket through {@see ClosureApplicationService} (audited and
 * auto-reversible). Policies authored as `propose`/`notify_only` are unaffected.
 *
 * Every policy is evaluated on every run, and a proposal is recorded only when its outcome
 * differs from the latest open proposal of the same policy for the ticket and the reporting
 * environment (see {@see ClosureApplicationService::apply()}). The contexts, and the open
 * proposals of a batch of tickets, are each read in a fixed number of queries.
 */
final readonly class ClosureCoordinator
{
    public function __construct(private ClosureApplicationService $application) {}

    /**
     * @return list<ClosureAudit>
     */
    public function forTicket(Ticket $ticket, ?string $reportingEnvironment = null): array
    {
        /** @var Collection<int, ClosurePolicy> $policies */
        $policies = ClosurePolicy::query()
            ->where('project_id', $ticket->project_id)
            ->where('is_active', true)
            ->get();

        return $this->forTickets(new EloquentCollection([$ticket]), $reportingEnvironment, $policies->groupBy('project_id'));
    }

    /**
     * Applies each ticket's project policies to a batch of tickets: the policies come
     * already loaded and grouped by project, the context is resolved once per ticket and
     * shared by its policies.
     *
     * @param  EloquentCollection<int, Ticket>  $tickets
     * @param  Collection<int|string, Collection<int, ClosurePolicy>>  $policiesByProject  active policies keyed by project id
     * @return list<ClosureAudit>
     */
    public function forTickets(EloquentCollection $tickets, ?string $reportingEnvironment, Collection $policiesByProject): array
    {
        $autoClose = (bool) config('sao.closure.auto_close.enabled', false);
        $openProposals = $this->openProposals($tickets, $reportingEnvironment);
        $contexts = $this->application->contextsFor($tickets, $reportingEnvironment);
        $audits = [];

        foreach ($tickets as $ticket) {
            foreach ($policiesByProject->get($ticket->project_id, new Collection) as $policy) {
                if (! $autoClose && $policy->action === ClosureAction::Close) {
                    // In-memory downgrade only, never persisted: the recorded audit is a
                    // proposal and no transition runs.
                    $policy->action = ClosureAction::Propose;
                }

                $audit = $this->application->apply(
                    $ticket,
                    $policy,
                    $reportingEnvironment,
                    context: $contexts[$ticket->getKey()],
                    openProposal: $openProposals[$ticket->getKey() . ':' . $policy->getKey()] ?? null,
                );

                if ($audit instanceof ClosureAudit) {
                    $audits[] = $audit;
                }
            }
        }

        return $audits;
    }

    /**
     * @param  EloquentCollection<int, Ticket>  $tickets
     * @return array<string, ClosureAudit> the latest open proposal, keyed by "ticket id:policy id"
     */
    private function openProposals(EloquentCollection $tickets, ?string $reportingEnvironment): array
    {
        if ($tickets->isEmpty()) {
            return [];
        }

        $latest = [];

        ClosureAudit::query()
            ->whereIn('ticket_id', $tickets->modelKeys())
            ->where('action', ClosureAction::Propose->value)
            ->whereNull('reopened_at')
            ->whereNotNull('closure_policy_id')
            ->when(
                $reportingEnvironment === null,
                static fn (Builder $query): Builder => $query->whereNull('reporting_environment'),
                static fn (Builder $query): Builder => $query->where('reporting_environment', $reportingEnvironment),
            )
            ->orderBy('id')
            ->get()
            ->each(static function (ClosureAudit $audit) use (&$latest): void {
                $latest[$audit->ticket_id . ':' . $audit->closure_policy_id] = $audit;
            });

        return $latest;
    }
}
