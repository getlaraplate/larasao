<?php

declare(strict_types=1);

namespace Laraplate\SAO\Drivers\External;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laraplate\SAO\Drivers\Contracts\DriverInterface;
use Laraplate\SAO\Drivers\Contracts\IssuesCapability;
use Laraplate\SAO\Drivers\Support\BindingContext;
use Laraplate\SAO\Drivers\Support\ConfigurationField;
use Laraplate\SAO\Drivers\Support\ConnectionContext;
use Laraplate\SAO\Drivers\Support\DriverConfigurationSchema;
use Laraplate\SAO\Drivers\Support\HealthCheckResult;
use Laraplate\SAO\Drivers\Support\NormalizedIssue;
use Laraplate\SAO\Drivers\Support\Page;
use Laraplate\SAO\Drivers\Support\ReadsExternalPayloads;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Enums\IngestMode;
use Laraplate\SAO\Exceptions\RemoteRejectedException;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Override;
use Throwable;

/**
 * The `issues` driver for Gitea, over its GitHub-shaped REST API. Authentication
 * is a token in the `Authorization: token <token>` header; the binding's
 * `remoteIdentifier` is `owner/repo`. Pagination follows the `Link` header's
 * `rel="next"`. Gitea has no native priority, and its status is the issue
 * `state` (open/closed) mapped through the binding map. Pull requests share the
 * issues endpoint and are filtered out.
 */
final readonly class GiteaDriver implements DriverInterface, IssuesCapability
{
    use ReadsExternalPayloads;

    private const int DEFAULT_PAGE_SIZE = 30;

    #[Override]
    public function key(): string
    {
        return 'gitea';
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
        return new DriverConfigurationSchema([
            new ConfigurationField('token', 'string', 'Gitea access token', required: true, secret: true),
            new ConfigurationField('page_size', 'integer', 'Issues fetched per page', required: false),
        ]);
    }

    #[Override]
    public function healthCheck(ConnectionContext $context): HealthCheckResult
    {
        if ($context->baseUrl === null) {
            return HealthCheckResult::unhealthy('No base URL configured for the Gitea connection.');
        }

        try {
            $response = $this->client($context)->get('/version');
        } catch (Throwable $exception) {
            return HealthCheckResult::unhealthy($exception->getMessage());
        }

        return $response->successful()
            ? HealthCheckResult::healthy()
            : HealthCheckResult::unhealthy("Gitea returned HTTP {$response->status()}.");
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Override]
    public function lookup(BindingContext $context, string $remoteId): ?array
    {
        $response = $this->connection($context)->get($this->repoPath($context) . "/issues/{$remoteId}");

        if ($response->status() === 404) {
            return null;
        }

        $issue = $response->json();

        return is_array($issue) && isset($issue['number']) ? $this->normalize($context, $issue)->toArray() : null;
    }

    #[Override]
    public function list(BindingContext $context, ?string $cursor = null, ?CarbonImmutable $updatedSince = null): Page
    {
        $page = $cursor === null ? 1 : (int) $cursor;

        $response = RemoteUnavailableException::around(fn (): Response => $this->connection($context)->get($this->repoPath($context) . '/issues', [
            'state' => 'all',
            'type' => 'issues',
            'limit' => $this->pageSize($context),
            'page' => $page,
        ]));

        RemoteRejectedException::throwUnlessSuccessful($response);

        /** @var list<array<string, mixed>> $rows */
        $rows = $response->json() ?? [];

        $items = [];

        foreach ($rows as $row) {
            // The issues endpoint also returns pull requests; they carry a
            // `pull_request` object and are not tickets.
            if (! isset($row['pull_request'])) {
                $items[] = $this->normalize($context, $row)->toArray();
            }
        }

        return new Page(
            array_values($items),
            nextCursor: $this->nextPageFromLink($response->header('Link')),
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function create(BindingContext $context, array $attributes): array
    {
        $response = $this->connection($context)->post($this->repoPath($context) . '/issues', $this->toGiteaIssue($attributes));

        /** @var array<string, mixed> $issue */
        $issue = $response->json() ?? [];

        return $this->normalize($context, $issue)->toArray();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    #[Override]
    public function update(BindingContext $context, string $remoteId, array $attributes): array
    {
        $response = $this->connection($context)->patch($this->repoPath($context) . "/issues/{$remoteId}", $this->toGiteaIssue($attributes));

        /** @var array<string, mixed> $issue */
        $issue = $response->json() ?? [];

        return $this->normalize($context, $issue)->toArray();
    }

    #[Override]
    public function comment(BindingContext $context, string $remoteId, string $body): void
    {
        $this->connection($context)->post($this->repoPath($context) . "/issues/{$remoteId}/comments", [
            'body' => $body,
        ]);
    }

    /**
     * @param  array<string, string>  $statusMap  Remote state (open/closed) → canonical category.
     */
    #[Override]
    public function translateStatus(array $statusMap, string $remoteStatus): ?string
    {
        return $statusMap[$remoteStatus] ?? null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function toGiteaIssue(array $attributes): array
    {
        $issue = [];

        if (array_key_exists('title', $attributes)) {
            $issue['title'] = $attributes['title'];
        }

        if (array_key_exists('body', $attributes)) {
            $issue['body'] = $attributes['body'];
        } elseif (array_key_exists('description', $attributes)) {
            $issue['body'] = $attributes['description'];
        }

        if (array_key_exists('state', $attributes)) {
            $issue['state'] = $attributes['state'];
        }

        return $issue;
    }

    /**
     * @param  array<string, mixed>  $issue
     */
    private function normalize(BindingContext $context, array $issue): NormalizedIssue
    {
        $number = self::stringOr($issue['number'] ?? '');
        $repo = $context->remoteIdentifier;

        return new NormalizedIssue(
            remoteId: $number,
            title: self::stringOr($issue['title'] ?? ''),
            key: $repo !== null && $number !== '' ? "{$repo}#{$number}" : null,
            body: self::stringOrNull($issue['body']),
            remoteStatus: self::stringOrNull($issue['state']),
            remotePriority: null,
            assignee: $this->assigneeLogin($issue),
            url: self::stringOrNull($issue['html_url']),
            createdAt: self::stringOrNull($issue['created_at']),
            updatedAt: self::stringOrNull($issue['updated_at']),
        );
    }

    /**
     * @param  array<string, mixed>  $issue
     */
    private function assigneeLogin(array $issue): ?string
    {
        $assignee = $issue['assignee'] ?? null;

        return is_array($assignee) ? self::stringOrNull($assignee['login'] ?? null) : null;
    }

    private function nextPageFromLink(?string $link): ?string
    {
        if ($link === null) {
            return null;
        }

        if (preg_match('/<[^>]*[?&]page=(\d+)[^>]*>;\s*rel="next"/', $link, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function repoPath(BindingContext $context): string
    {
        return '/repos/' . (string) $context->remoteIdentifier;
    }

    private function pageSize(BindingContext $context): int
    {
        $configured = $context->config['page_size'] ?? null;

        return $configured === null ? self::DEFAULT_PAGE_SIZE : max(1, (int) $configured);
    }

    private function connection(BindingContext $context): PendingRequest
    {
        return $this->client($context->connection);
    }

    private function client(ConnectionContext $context): PendingRequest
    {
        $token = self::stringOr($context->credentials['token'] ?? '');

        return Http::baseUrl((string) $context->baseUrl)
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'Authorization' => "token {$token}",
            ]);
    }
}
