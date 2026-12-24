<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\Contracts;

use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\Page;

/**
 * Read commits and ranges, compare branches, read a file at a ref, open PRs.
 *
 * Contract shape only in phase 3a; a real driver implements it in phase 5.
 */
interface VcsCapability
{
    public function commits(BindingContext $context, string $range, ?string $cursor = null): Page;

    /**
     * @return array<string, mixed>
     */
    public function compare(BindingContext $context, string $base, string $head): array;

    /**
     * Whether `$sha` is reachable from `$ref` (a branch, tag or commit): true when the
     * ref contains the commit (the commit itself counts), false when it does not
     * (diverged or behind), null when the driver cannot tell.
     *
     * Null covers an unknown commit or ref, a sha too short or not hexadecimal to be
     * asked about, a refused request and an unexpected response. When the remote is
     * rate limited or unavailable (429, 5xx, a 403 reporting the rate limit spent) it
     * throws {@see \Laraplate\SAO\Exceptions\RemoteUnavailableException} instead, so
     * the caller retries rather than storing an answer. A caller must not store null
     * as false: null is retried.
     */
    public function containsCommit(BindingContext $context, string $sha, string $ref): ?bool;

    public function fileAtRef(BindingContext $context, string $path, string $ref): ?string;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function openPullRequest(BindingContext $context, array $attributes): array;
}
