<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Laraplate\SAO\Data\FixStatus;
use Laraplate\SAO\Enums\ReleaseStatus;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\FixPresence;
use Laraplate\SAO\Models\Release;
use Laraplate\SAO\Models\Ticket;

/**
 * Reads a ticket's fix-propagation state from persisted facts: the merged
 * pull request, the shipped release attributed to it, and which of the
 * project's environments run that release's version. Answers "already fixed
 * on dev, deploy missing" without calling any driver. Containment per
 * environment (does the running commit hold the fix?) is read from the
 * persisted {@see FixPresence} rows.
 */
final class FixStatusResolver
{
    /**
     * A ticket whose project was deleted still resolves, with no environments.
     */
    public function forTicket(Ticket $ticket, ?string $reportingEnvironment = null): FixStatus
    {
        return $this->forTickets(new Collection([$ticket]), $reportingEnvironment)[$ticket->getKey()];
    }

    /**
     * The fix status of a batch of tickets, read with a fixed number of queries whatever the batch size:
     * the merged fix pull requests, the shipped releases, the environments of the projects and the
     * presence rows are each read once for all the tickets.
     *
     * @param  Collection<int, Ticket>  $tickets
     * @return array<int, FixStatus> keyed by ticket id
     */
    public function forTickets(Collection $tickets, ?string $reportingEnvironment = null): array
    {
        if ($tickets->isEmpty()) {
            return [];
        }

        $ticketIds = $tickets->modelKeys();

        $mergedTicketIds = array_flip(ChangeRef::query()
            ->whereIn('ticket_id', $ticketIds)
            ->mergedPullRequests()
            ->fixes()
            ->pluck('ticket_id')
            ->all());

        $projectIds = $tickets->filter(static fn (Ticket $ticket): bool => $ticket->project !== null)->pluck('project_id')->unique()->all();
        $environmentsByProject = $projectIds === []
            ? new Collection
            : Environment::query()->whereIn('project_id', $projectIds)->orderBy('name')->get()->groupBy('project_id');

        $shippedByTicket = Ticket::query()
            ->whereKey($ticketIds)
            ->with(['releases' => static fn (Relation $releases) => $releases
                ->where('status', ReleaseStatus::Shipped->value)
                ->orderByDesc('released_at')])
            ->get()
            ->mapWithKeys(static fn (Ticket $ticket): array => [$ticket->getKey() => $ticket->releases->first()]);

        $running = $environmentsByProject->flatten()->filter(static fn (Environment $environment): bool => $environment->current_commit !== null);
        $presences = $running->isEmpty() ? new Collection : $this->presenceRows($ticketIds, $running->pluck('id')->all());

        $statuses = [];

        foreach ($tickets as $ticket) {
            $environments = $ticket->project === null
                ? new Collection
                : $environmentsByProject->get($ticket->project_id, new Collection);

            [$contained, $notContained] = $this->containment($environments, $presences->get($ticket->getKey(), new Collection));
            $shippedRelease = $shippedByTicket->get($ticket->getKey());
            $merged = isset($mergedTicketIds[$ticket->getKey()]);

            $statuses[$ticket->getKey()] = $shippedRelease instanceof Release
                ? $this->shipped($merged, $shippedRelease, $environments, $reportingEnvironment, $contained, $notContained)
                : new FixStatus(
                    pull_request_merged: $merged,
                    fix_released: false,
                    released_version: null,
                    deployed_environments: [],
                    missing_environments: [],
                    deployed_there: $reportingEnvironment === null ? null : false,
                    contained_environments: $contained,
                    not_contained_environments: $notContained,
                );
        }

        return $statuses;
    }

    /**
     * @param  Collection<int, Environment>  $environments
     * @param  list<string>  $contained
     * @param  list<string>  $notContained
     */
    private function shipped(bool $merged, Release $shippedRelease, Collection $environments, ?string $reportingEnvironment, array $contained, array $notContained): FixStatus
    {
        $version = $shippedRelease->version;

        $deployed = $environments
            ->filter(fn (Environment $environment): bool => $environment->current_version === $version)
            ->map(fn (Environment $environment): string => $environment->name)
            ->values()
            ->all();

        $missing = $environments
            ->reject(fn (Environment $environment): bool => $environment->current_version === $version)
            ->map(fn (Environment $environment): string => $environment->name)
            ->values()
            ->all();

        return new FixStatus(
            pull_request_merged: $merged,
            fix_released: true,
            released_version: $version,
            deployed_environments: $deployed,
            missing_environments: $missing,
            deployed_there: $reportingEnvironment === null
                ? null
                : in_array($reportingEnvironment, $deployed, true),
            contained_environments: $contained,
            not_contained_environments: $notContained,
        );
    }

    /**
     * The presence rows of the `Fixes` change refs of the tickets, grouped by ticket id.
     *
     * @param  list<int|string>  $ticketIds
     * @param  list<int|string>  $environmentIds
     * @return Collection<int|string, Collection<int, FixPresence>>
     */
    private function presenceRows(array $ticketIds, array $environmentIds): Collection
    {
        $refs = ChangeRef::query()->whereIn('ticket_id', $ticketIds)->fixes()->get(['id', 'ticket_id'])->pluck('ticket_id', 'id');

        if ($refs->isEmpty()) {
            return new Collection;
        }

        return FixPresence::query()
            ->whereIn('change_ref_id', ChangeRef::query()->whereIn('ticket_id', $ticketIds)->fixes()->select('id'))
            ->whereIn('environment_id', $environmentIds)
            ->get(['change_ref_id', 'environment_id', 'deployed_commit', 'contained'])
            ->groupBy(static fn (FixPresence $presence): int|string => $refs[$presence->change_ref_id]);
    }

    /**
     * Which environments contain the ticket's fix, read from the presence rows of its
     * `Fixes` change refs.
     *
     * Only rows whose `deployed_commit` is the environment's current commit count; a row for an
     * older commit says nothing about what runs now. Among those current rows, one `true` makes
     * the environment contained (a ticket may be fixed by several change refs and one carrying
     * the fix is enough); otherwise it is not contained when at least one row is `false`. Rows
     * that are all `null` (the VCS could not tell) or absent put it in neither list.
     *
     * @param  Collection<int, Environment>  $environments  the ticket's project environments
     * @param  Collection<int, FixPresence>  $presences  the presence rows of the ticket's fix refs
     * @return array{0: list<string>, 1: list<string>} contained and not contained environment names, sorted
     */
    private function containment(Collection $environments, Collection $presences): array
    {
        $running = $environments->filter(static fn (Environment $environment): bool => $environment->current_commit !== null);

        if ($running->isEmpty()) {
            return [[], []];
        }

        $rows = $presences->groupBy('environment_id');
        $contained = [];
        $notContained = [];

        foreach ($running as $environment) {
            $current = $rows->get($environment->id, new Collection)
                ->filter(static fn (FixPresence $presence): bool => $presence->deployed_commit === $environment->current_commit);

            if ($current->contains(static fn (FixPresence $presence): bool => $presence->contained === true)) {
                $contained[] = $environment->name;
            } elseif ($current->contains(static fn (FixPresence $presence): bool => $presence->contained === false)) {
                $notContained[] = $environment->name;
            }
        }

        sort($contained);
        sort($notContained);

        return [$contained, $notContained];
    }
}
