<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laraplate\SAO\Models\Deployment;
use Laraplate\SAO\Models\FixPresence;
use Laraplate\SAO\Models\IngestEvent;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\SignalOccurrence;
use Laraplate\SAO\Models\Ticket;

/**
 * Hard-deletes aged, high-volume data so the SAO store does not grow without
 * bound. Every method returns the number of rows removed (or that would be, in
 * dry-run) and deletes for real only when `$dryRun` is false — retention frees
 * disk, so it force-deletes rather than soft-deletes.
 *
 * DB foreign-key cascades do the child cleanup: pruning a signal drops its
 * occurrences, pruning a ticket drops its comments/change-refs/links/releases.
 * Closed-project pruning keeps the project, its environments and releases as
 * anagraphic data and removes only the heavy tails.
 */
final readonly class RetentionService
{
    private const int DELETE_CHUNK_SIZE = 5000;

    public function pruneSignalOccurrences(int $days, bool $dryRun): int
    {
        return $this->purge(
            SignalOccurrence::query()->where('occurred_at', '<', $this->cutoff($days)),
            $dryRun,
        );
    }

    public function pruneIngestEvents(int $days, bool $dryRun): int
    {
        return $this->purge(
            IngestEvent::query()->where('created_at', '<', $this->cutoff($days)),
            $dryRun,
        );
    }

    /**
     * Prune deployments older than the window, keeping the most recent per
     * (project, environment) so the version census stays valid.
     *
     * The key inside MAX() goes through the grammar and its alias is no reserved word: `id` is one on Db2.
     */
    public function pruneDeployments(int $days, bool $dryRun): int
    {
        $latest = Deployment::query();
        $latestIds = $latest
            ->selectRaw('MAX(' . $latest->getGrammar()->wrap($latest->getModel()->getKeyName()) . ') as latest_id')
            ->groupBy('project_id', 'environment_id')
            ->pluck('latest_id')
            ->all();

        $query = Deployment::query()
            ->where('started_at', '<', $this->cutoff($days))
            ->when($latestIds !== [], fn (Builder $builder): Builder => $builder->whereNotIn('id', $latestIds));

        return $this->purge($query, $dryRun);
    }

    /**
     * Prune fix presences about a commit the environment no longer runs: each
     * deploy supersedes the answers of the previous commit, and nothing reads
     * them again. An environment that reports no commit keeps its rows.
     */
    public function pruneSupersededFixPresences(bool $dryRun): int
    {
        $query = FixPresence::query()
            ->withTrashed()
            ->whereHas('environment', static fn (Builder $environment): Builder => $environment
                ->whereNotNull('current_commit')
                ->whereColumn($environment->qualifyColumn('current_commit'), '!=', (new FixPresence)->qualifyColumn('deployed_commit')));

        return $this->purge($query, $dryRun);
    }

    /**
     * Purge the heavy data of projects deactivated longer than the grace period.
     * The project, its environments and releases are kept as anagraphic records.
     */
    public function pruneClosedProjects(int $days, bool $dryRun): int
    {
        $projectIds = Project::query()
            ->where('is_active', false)
            ->where('updated_at', '<', $this->cutoff($days))
            ->pluck('id')
            ->all();

        if ($projectIds === []) {
            return 0;
        }

        $removed = 0;
        $removed += $this->purge(\Laraplate\SAO\Models\Signal::query()->whereIn('project_id', $projectIds), $dryRun);
        $removed += $this->purge(IngestEvent::query()->whereIn('project_id', $projectIds), $dryRun);
        $removed += $this->purge(Deployment::query()->whereIn('project_id', $projectIds), $dryRun);
        $removed += $this->purgeTickets($projectIds, $dryRun);

        return $removed;
    }

    /**
     * Tickets are removed one by one so the media library clears each ticket's
     * attachments; FK cascade takes the comments, change refs, links and releases.
     *
     * @param  list<int>  $projectIds
     */
    private function purgeTickets(array $projectIds, bool $dryRun): int
    {
        $query = Ticket::query()->whereIn('project_id', $projectIds);

        if ($dryRun) {
            return $query->count();
        }

        $removed = 0;

        $query->chunkById(500, function (Collection $tickets) use (&$removed): void {
            foreach ($tickets as $ticket) {
                $ticket->clearMediaCollection('attachments');
                $ticket->forceDelete();
                $removed++;
            }
        });

        return $removed;
    }

    /**
     * Deletes in bounded statements: each round finds the key that closes the next
     * chunk and deletes up to it, so a purge of millions of rows never runs as one
     * statement and never binds a list of ids. The last round, with fewer rows left
     * than a chunk, deletes the rest.
     *
     * @param  Builder<Model>  $query
     */
    private function purge(Builder $query, bool $dryRun): int
    {
        $base = $query->toBase();

        if ($dryRun) {
            return $base->count();
        }

        $key = $query->getModel()->getQualifiedKeyName();
        $removed = 0;

        do {
            $boundary = (clone $base)->orderBy($key)->offset(self::DELETE_CHUNK_SIZE - 1)->limit(1)->value($key);
            $statement = clone $base;

            if ($boundary !== null) {
                $statement->where($key, '<=', $boundary);
            }

            $removed += $statement->delete();
        } while ($boundary !== null);

        return $removed;
    }

    private function cutoff(int $days): CarbonInterface
    {
        return now()->subDays(max(0, $days));
    }
}
