<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Laraplate\SAO\Closure\ClosureContext;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketLink;

/**
 * Assembles a {@see ClosureContext} for a ticket from persisted facts alone, so
 * the conditions that read it stay pure. `now` is a parameter, not a clock read,
 * so a policy evaluation is reproducible in a test and in a replay.
 */
final class ClosureContextResolver
{
    public function __construct(private readonly FixStatusResolver $fixStatus) {}

    public function forTicket(Ticket $ticket, ?string $reportingEnvironment = null, ?CarbonInterface $now = null): ClosureContext
    {
        return $this->forTickets(new Collection([$ticket]), $reportingEnvironment, $now)[$ticket->getKey()];
    }

    /**
     * The contexts of a batch of tickets, read with a fixed number of queries whatever the batch size.
     *
     * @param  Collection<int, Ticket>  $tickets
     * @return array<int, ClosureContext> keyed by ticket id
     */
    public function forTickets(Collection $tickets, ?string $reportingEnvironment = null, ?CarbonInterface $now = null): array
    {
        if ($tickets->isEmpty()) {
            return [];
        }

        $now ??= CarbonImmutable::now();
        $fixes = $this->fixStatus->forTickets($tickets, $reportingEnvironment);
        $recurrences = $this->lastRecurrences($tickets, $reportingEnvironment);
        $linked = array_flip(TicketLink::query()->whereIn('ticket_id', $tickets->modelKeys())->distinct()->pluck('ticket_id')->all());
        $contexts = [];

        foreach ($tickets as $ticket) {
            $fix = $fixes[$ticket->getKey()];

            $contexts[$ticket->getKey()] = new ClosureContext(
                pull_request_merged: $fix->pull_request_merged,
                reporting_environment: $reportingEnvironment,
                last_recurrence_at: $recurrences[$ticket->getKey()] ?? null,
                fix_released: $fix->fix_released,
                fix_deployed_there: $fix->deployed_there ?? false,
                resolved_at: $this->resolvedAt($ticket),
                is_internal: ! isset($linked[$ticket->getKey()]),
                now: $now,
            );
        }

        return $contexts;
    }

    /**
     * The most recent occurrence of any of each ticket's signals in the reporting
     * environment, in two queries. Scoping to the environment is what keeps "no recurrence"
     * from counting silence on an unrelated stage as evidence.
     *
     * @param  Collection<int, Ticket>  $tickets
     * @return array<int, CarbonInterface>
     */
    private function lastRecurrences(Collection $tickets, ?string $reportingEnvironment): array
    {
        $signalTickets = Signal::query()->whereIn('ticket_id', $tickets->modelKeys())->get(['id', 'ticket_id'])->pluck('ticket_id', 'id');

        if ($signalTickets->isEmpty()) {
            return [];
        }

        $occurrences = SignalOccurrence::query()
            ->whereIn('signal_id', Signal::query()->whereIn('ticket_id', $tickets->modelKeys())->select('id'))
            ->when(
                $reportingEnvironment !== null,
                static fn (Builder $q): Builder => $q->where('environment', $reportingEnvironment),
            )
            ->toBase()
            ->groupBy('signal_id')
            ->selectRaw('signal_id, max(' . (new SignalOccurrence)->getConnection()->getQueryGrammar()->wrap('occurred_at') . ') as last_at')
            ->get();

        $last = [];

        foreach ($occurrences as $row) {
            $ticketId = (int) $signalTickets[$row->signal_id];
            $at = Date::parse($row->last_at);

            if (! isset($last[$ticketId]) || $at->greaterThan($last[$ticketId])) {
                $last[$ticketId] = $at;
            }
        }

        return $last;
    }

    /**
     * When the ticket entered the resolved category. SAO does not persist a
     * dedicated resolved timestamp, so the current status' category decides:
     * a resolved (fixed-but-unconfirmed) ticket reports its last change time.
     */
    private function resolvedAt(Ticket $ticket): ?CarbonInterface
    {
        if ($ticket->status?->category !== StatusCategory::Resolved) {
            return null;
        }

        return $ticket->updated_at;
    }
}
