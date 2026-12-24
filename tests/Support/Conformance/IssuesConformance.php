<?php

declare(strict_types=1);

namespace Laraplate\SAO\Tests\Support\Conformance;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laraplate\SAO\Drivers\Contracts\IssuesCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Exceptions\RemoteRejectedException;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;

/**
 * The battery every `issues` driver must pass. A driver is not done when it
 * works; it is done when it passes conformance (spec §12).
 */
final class IssuesConformance
{
    /**
     * @param  bool  $overHttp  false for a driver that does not talk to a remote tracker (in-memory, internal)
     */
    public static function assert(IssuesCapability $driver, BindingContext $context, bool $overHttp = true): void
    {
        self::assertPaginatesBeyondOnePage($driver, $context);
        self::assertAcceptsUpdatedSince($driver, $context);
        self::assertLookup($driver, $context);
        self::assertWrites($driver, $context);
        self::assertStatusTranslationUsesTheMap($driver);

        if ($overHttp) {
            self::assertErrorPageIsNeverAnEmptyPage($driver, $context);
        }
    }

    /**
     * A non-2xx page must stop the walk: read as an empty page it would end the import
     * as Completed with partial history. Replaces the fake of the test, so it runs last.
     */
    private static function assertErrorPageIsNeverAnEmptyPage(IssuesCapability $driver, BindingContext $context): void
    {
        Http::swap(new Factory);

        Http::fake(['*' => Http::response(['message' => 'unavailable'], 503)]);
        expect(fn (): mixed => $driver->list($context))->toThrow(RemoteUnavailableException::class);

        Http::swap(new Factory);

        Http::fake(['*' => Http::response(['message' => 'Unauthorized'], 401)]);
        expect(fn (): mixed => $driver->list($context))->toThrow(RemoteRejectedException::class);
    }

    private static function assertPaginatesBeyondOnePage(IssuesCapability $driver, BindingContext $context): void
    {
        $ids = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $driver->list($context, $cursor);

            foreach ($page->items as $item) {
                $ids[] = $item['remote_id'] ?? null;
            }

            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 100);

        // More than one page proves cursor following, not a first-page-only read.
        expect($pages)->toBeGreaterThan(1)
            ->and($ids)->toBe(array_values(array_unique($ids)))
            ->and($ids)->not->toContain(null);
    }

    private static function assertAcceptsUpdatedSince(IssuesCapability $driver, BindingContext $context): void
    {
        $page = $driver->list($context, null, CarbonImmutable::now()->subDay());

        // A driver that can filter by update time may return less, one that cannot returns all; either is a valid page.
        expect($page->items)->toBeArray()
            ->and(array_column($page->items, 'remote_id'))->not->toContain(null);
    }

    private static function assertLookup(IssuesCapability $driver, BindingContext $context): void
    {
        $first = $driver->list($context)->items[0]['remote_id'];

        expect($driver->lookup($context, (string) $first))->toBeArray()
            ->and($driver->lookup($context, 'does-not-exist'))->toBeNull();
    }

    private static function assertWrites(IssuesCapability $driver, BindingContext $context): void
    {
        $created = $driver->create($context, ['title' => 'Conformance']);
        expect($created)->toHaveKey('remote_id');

        $updated = $driver->update($context, (string) $created['remote_id'], ['title' => 'Changed']);
        expect($updated['title'])->toBe('Changed');

        $driver->comment($context, (string) $created['remote_id'], 'a comment');
    }

    private static function assertStatusTranslationUsesTheMap(IssuesCapability $driver): void
    {
        expect($driver->translateStatus(['Done' => 'resolved'], 'Done'))->toBe('resolved')
            ->and($driver->translateStatus(['Done' => 'resolved'], 'Unmapped'))->toBeNull();
    }
}
