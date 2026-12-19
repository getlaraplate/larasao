<?php

declare(strict_types=1);

namespace Laraplate\SAO\Attribution;

use Laraplate\SAO\Drivers\Contracts\ReleasesCapability;
use Laraplate\SAO\Drivers\Contracts\VcsCapability;
use Laraplate\SAO\Drivers\DriverRegistry;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionCredentialResolver;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\ChangeRefRelation;
use Laraplate\SAO\Enums\ChangeRefType;
use Laraplate\SAO\Enums\TicketReleaseState;
use Laraplate\SAO\Models\ChangeRef;
use Laraplate\SAO\Models\ProjectBinding;
use Laraplate\SAO\Models\TicketRelease;

/**
 * The pull transport for code-to-work attribution: it walks a `vcs` binding's
 * commits, extracts ticket references from each message through
 * {@see CodeReferenceWriter}, and — when the same driver also exposes `releases` —
 * attributes each fixing commit to the release that carries it via
 * {@see ReleaseAttributionService}.
 *
 * Idempotent (the writer upserts), so re-scanning a branch is safe and
 * backfillable. Page walking is bounded like the issue poller.
 */
final readonly class VcsScanService
{
    private const int MAX_PAGES = 1000;

    public function __construct(
        private DriverRegistry $registry,
        private ConnectionCredentialResolver $resolver,
        private CodeReferenceWriter $writer,
        private ReleaseAttributionService $releaseAttribution,
    ) {}

    public function scan(ProjectBinding $binding, string $range): VcsScanReport
    {
        if ($binding->capability !== Capability::Vcs) {
            return VcsScanReport::skipped();
        }

        $driver = $this->registry->get($binding->remoteConnection->driver_key);

        if (! $driver instanceof VcsCapability) {
            return VcsScanReport::skipped();
        }

        $context = $binding->bindingContext($this->resolver);
        $releases = $driver instanceof ReleasesCapability ? $driver : null;

        $commitsScanned = 0;
        $fixLinks = 0;
        $mentionLinks = 0;
        $releasesAttributed = 0;
        $unknownKeys = [];
        $tags = null;
        $shippedTicketIds = [];
        $pages = 0;
        $truncated = false;
        $cursor = null;

        do {
            if ($pages >= self::MAX_PAGES) {
                $truncated = true;

                break;
            }

            $page = $driver->commits($context, $range, $cursor);
            $pages++;

            foreach ($page->items as $commit) {
                $sha = (string) ($commit['sha'] ?? '');

                if ($sha === '') {
                    continue;
                }

                $commitsScanned++;

                $outcome = $this->writer->write(new CodeReference(
                    type: ChangeRefType::Commit,
                    identifier: $sha,
                    text: (string) ($commit['message'] ?? ''),
                    url: isset($commit['url']) ? (string) $commit['url'] : null,
                    source: $driver->key(),
                    commitSha: $sha,
                ));

                $unknownKeys = [...$unknownKeys, ...$outcome->unknownKeys];

                foreach ($outcome->changeRefs as $changeRef) {
                    if ($changeRef->relation === ChangeRefRelation::Fixes) {
                        $fixLinks++;
                        $releasesAttributed += $this->attributeRelease($changeRef, $sha, $releases, $context, $tags, $shippedTicketIds);
                    } else {
                        $mentionLinks++;
                    }
                }
            }

            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return new VcsScanReport(
            processed: true,
            commitsScanned: $commitsScanned,
            fixLinks: $fixLinks,
            mentionLinks: $mentionLinks,
            releasesAttributed: $releasesAttributed,
            unknownKeys: array_values(array_unique($unknownKeys)),
            pages: $pages,
            truncated: $truncated,
        );
    }

    /**
     * The tags are read on the first fixing commit and kept for the rest of the scan; a ticket that already has a
     * shipped attribution is not attributed again, since a shipped attribution is never walked back.
     *
     * @param  list<array<string, mixed>>|null  $tags
     * @param  array<int, true>  $shippedTicketIds  tickets known to carry a shipped attribution
     */
    private function attributeRelease(ChangeRef $changeRef, string $sha, ?ReleasesCapability $releases, BindingContext $context, ?array &$tags, array &$shippedTicketIds): int
    {
        if ($releases === null || $changeRef->ticket === null) {
            return 0;
        }

        $ticketId = (int) $changeRef->ticket->getKey();

        if (isset($shippedTicketIds[$ticketId]) || $this->hasShippedAttribution($ticketId)) {
            $shippedTicketIds[$ticketId] = true;

            return 0;
        }

        $tags ??= $releases->tags($context)->items;

        $ticketRelease = $this->releaseAttribution->attribute($changeRef->ticket, $sha, $releases, $context, $tags);

        if ($ticketRelease?->state === TicketReleaseState::Shipped) {
            $shippedTicketIds[$ticketId] = true;
        }

        return $ticketRelease !== null ? 1 : 0;
    }

    private function hasShippedAttribution(int $ticketId): bool
    {
        return TicketRelease::query()
            ->where('ticket_id', $ticketId)
            ->where('state', TicketReleaseState::Shipped->value)
            ->exists();
    }
}
