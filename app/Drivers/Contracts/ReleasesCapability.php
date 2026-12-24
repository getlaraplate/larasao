<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\Contracts;

use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\Page;

/**
 * List tags and find the first tag containing a commit.
 *
 * Contract shape gets a full conformance battery in phase 3a; a real driver
 * implements it in phase 5.
 */
interface ReleasesCapability
{
    public function tags(BindingContext $context, ?string $cursor = null): Page;

    /**
     * @param  list<array<string, mixed>>|null  $tags  the tags to look through, when the caller already
     *                                                 read them (a scan reads them once for all its commits)
     */
    public function firstTagContaining(BindingContext $context, string $commitSha, ?array $tags = null): ?string;
}
