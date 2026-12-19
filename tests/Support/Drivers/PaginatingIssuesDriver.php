<?php

declare(strict_types=1);

namespace Laraplate\SAO\Tests\Support\Drivers;

use Carbon\CarbonImmutable;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\IssuesCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\NormalizedIssue;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestMode;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Override;

/**
 * An issues driver that returns `$perPage` issues per page (one by default), so a
 * poller test can prove the list loop follows `nextCursor` to the end instead of
 * reading only the first page. Each issue carries a distinct remote id; `pageReads`
 * counts how many times the driver was asked for a page. `$total` is the number of
 * issues, `$duplicateItems` lists every issue of a page twice.
 */
final class PaginatingIssuesDriver implements DriverInterface, IssuesCapability
{
    public int $pageReads = 0;

    /**
     * The `updatedSince` argument of every list() call, in order.
     *
     * @var list<CarbonImmutable|null>
     */
    public array $updatedSinceSeen = [];

    /**
     * The 1-based read that answers as a rate-limited remote (429), or null for never.
     */
    public ?int $unavailableOnRead = null;

    public bool $duplicateItems = false;

    public function __construct(private readonly int $total = 3, private readonly int $perPage = 1) {}

    #[Override]
    public function key(): string
    {
        return 'paginating';
    }

    /**
     * @return list<Capability>
     */
    #[Override]
    public function capabilities(): array
    {
        return [Capability::Issues];
    }

    /**
     * @return list<IngestMode>
     */
    #[Override]
    public function ingestModes(): array
    {
        return [IngestMode::Pull];
    }

    #[Override]
    public function configurationSchema(): DriverConfigurationSchema
    {
        return new DriverConfigurationSchema([]);
    }

    #[Override]
    public function healthCheck(ConnectionContext $context): HealthCheckResult
    {
        return HealthCheckResult::healthy();
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Override]
    public function lookup(BindingContext $context, string $remoteId): ?array
    {
        return (new NormalizedIssue(remoteId: $remoteId, title: "Remote {$remoteId}"))->toArray();
    }

    #[Override]
    public function list(BindingContext $context, ?string $cursor = null, ?CarbonImmutable $updatedSince = null): Page
    {
        $this->pageReads++;
        $this->updatedSinceSeen[] = $updatedSince;

        if ($this->unavailableOnRead === $this->pageReads) {
            throw new RemoteUnavailableException('rate limited', 429, 7);
        }

        $first = $cursor === null ? 0 : (int) $cursor;
        $last = min($first + $this->perPage, $this->total);

        $items = [];

        for ($number = $first + 1; $number <= $last; $number++) {
            $item = (new NormalizedIssue(remoteId: "r-{$number}", title: "Issue {$number}"))->toArray();
            $items[] = $item;

            if ($this->duplicateItems) {
                $items[] = $item;
            }
        }

        return new Page($items, nextCursor: $last < $this->total ? (string) $last : null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function create(BindingContext $context, array $attributes): array
    {
        return (new NormalizedIssue(remoteId: 'new', title: $attributes['title'] ?? ''))->toArray();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function update(BindingContext $context, string $remoteId, array $attributes): array
    {
        return (new NormalizedIssue(remoteId: $remoteId, title: $attributes['title'] ?? ''))->toArray();
    }

    #[Override]
    public function comment(BindingContext $context, string $remoteId, string $body): void {}

    /**
     * @param  array<string, string>  $statusMap
     */
    #[Override]
    public function translateStatus(array $statusMap, string $remoteStatus): ?string
    {
        return $statusMap[$remoteStatus] ?? null;
    }
}
