<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\SAO\Data\SyncReport;
use Laraplate\SAO\Drivers\Contracts\IssuesCapability;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\Support\ConnectionCredentialResolver;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Models\ProjectBinding;

/**
 * Pulls a whole `issues` binding: it pages the driver's issue list to
 * completion and reconciles every issue into SAO through {@see IssueSyncService}.
 *
 * This is the outbound-poll counterpart to the inbound webhook transport — it is
 * how SAO stays current with trackers that offer no push. Each page follows the
 * driver's `nextCursor` until it runs dry; a page cap guards against a driver
 * that never terminates, and hitting it is reported (never a silent stop). A
 * binding that does not sync inbound, or whose driver is not an issues driver,
 * is reported as unprocessed rather than touched.
 *
 * The poll is incremental. The binding's `issues_synced_until` watermark is the
 * start time of the last poll that walked every page, set back by
 * `sao.issue_sync.watermark_overlap_minutes` so clock skew, replica lag or a late
 * commit on the tracker cannot make an issue slip between two polls; the next
 * poll hands it to the driver as `updatedSince`, so a driver that can filter
 * returns only what changed. The watermark advances only once the walk is
 * complete and never moves backwards, so a crash, an error answer (a driver
 * throws on every non-2xx) or a truncated walk re-reads from the old one: the
 * reconcile is idempotent by `TicketLink`, and nothing is ever skipped. Each page's links are loaded with
 * their tickets in two queries rather than one lookup per issue.
 */
final readonly class IssueSyncPoller
{
    private const int MAX_PAGES = 1000;

    public function __construct(
        private DriverRegistry $registry,
        private ConnectionCredentialResolver $resolver,
        private IssueSyncService $sync,
    ) {}

    public function poll(ProjectBinding $binding): SyncReport
    {
        if ($binding->capability !== Capability::Issues || ! $binding->sync_direction->syncsInbound()) {
            return SyncReport::skipped();
        }

        $driver = $this->registry->get($binding->remoteConnection->driver_key);

        if (! $driver instanceof IssuesCapability) {
            return SyncReport::skipped();
        }

        $context = $binding->bindingContext($this->resolver);
        $startedAt = CarbonImmutable::now();
        $updatedSince = $binding->issues_synced_until === null
            ? null
            : CarbonImmutable::instance($binding->issues_synced_until);

        $outcomes = [];
        $pages = 0;
        $cursor = null;
        $truncated = false;

        do {
            if ($pages >= self::MAX_PAGES) {
                $truncated = true;

                break;
            }

            $page = $driver->list($context, $cursor, $updatedSince);
            $pages++;

            $items = $this->sync->distinctByRemoteId($page->items);
            $links = $this->sync->preloadLinks($binding, $items);

            foreach ($items as $issue) {
                $outcome = $this->sync->reconcile($binding, $issue, $links);
                $outcomes[$outcome->value] = ($outcomes[$outcome->value] ?? 0) + 1;
            }

            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        if (! $truncated) {
            $this->advanceWatermark($binding, $startedAt->subMinutes(max(0, (int) config('sao.issue_sync.watermark_overlap_minutes', 10))));
        }

        return new SyncReport($outcomes, $pages, processed: true, truncated: $truncated);
    }

    /**
     * Moves the watermark forward only: a stored value that is already as new as
     * `$until` (a longer-running poll finished later, an operator set it) stays.
     */
    private function advanceWatermark(ProjectBinding $binding, CarbonImmutable $until): void
    {
        $moved = ProjectBinding::query()
            ->whereKey($binding->getKey())
            ->where(static fn (Builder $query): Builder => $query
                ->whereNull('issues_synced_until')
                ->orWhere('issues_synced_until', '<', $until))
            ->update(['issues_synced_until' => $until]);

        if ($moved === 0) {
            return;
        }

        $binding->setAttribute('issues_synced_until', $until);
        $binding->syncOriginalAttribute('issues_synced_until');
    }
}
