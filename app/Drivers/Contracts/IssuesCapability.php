<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\Contracts;

use Carbon\CarbonImmutable;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\Page;

/**
 * Create/update tickets, comment, look up by key, and translate statuses.
 *
 * Status translation takes the binding-provided map (spec §5): statuses are
 * per-installation, so no driver may hardcode that "Risolto" means resolved.
 */
interface IssuesCapability
{
    /**
     * @return array<string, mixed>|null
     */
    public function lookup(BindingContext $context, string $remoteId): ?array;

    /**
     * One page of the tracker's issues. A driver whose API can filter by update
     * time returns only the issues changed at or after `$updatedSince` (the poll
     * watermark); one that cannot ignores it and returns everything, which the
     * idempotent reconcile absorbs.
     *
     * A driver must never return an error answer as a page: the poller advances the
     * watermark after a walk that ends without an exception, so any non-2xx response
     * has to throw. A 429, a 5xx, a rate-limited 403 and a connection failure throw
     * {@see \Laraplate\SAO\Exceptions\RemoteUnavailableException}; any other 4xx
     * throws {@see \Laraplate\SAO\Exceptions\RemoteRejectedException}.
     */
    public function list(BindingContext $context, ?string $cursor = null, ?CarbonImmutable $updatedSince = null): Page;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function create(BindingContext $context, array $attributes): array;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function update(BindingContext $context, string $remoteId, array $attributes): array;

    public function comment(BindingContext $context, string $remoteId, string $body): void;

    /**
     * @param  array<string, string>  $statusMap  Remote status name → canonical category.
     */
    public function translateStatus(array $statusMap, string $remoteStatus): ?string;
}
