<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

/**
 * The transport-level answer to one webhook delivery: a short machine label and
 * the HTTP status the endpoint answers with.
 *
 * A forged or misrouted delivery is a permanent client error (401/422) and is
 * never persisted. An authentic delivery is always accepted (202) as soon as it
 * is stored, before it is processed: `received` the first time, and
 * `already-received` for a re-delivery of a delivery id the connection already
 * holds, so the sender stops retrying. What processing made of it survives as an
 * auditable {@see \Laraplate\SAO\Models\IngestEvent}.
 */
final readonly class WebhookIngestOutcome
{
    private function __construct(
        public string $result,
        public int $httpStatus,
    ) {}

    public static function unsupported(string $reason): self
    {
        return new self($reason, 422);
    }

    public static function unauthorized(): self
    {
        return new self('signature-verification-failed', 401);
    }

    public static function accepted(string $result): self
    {
        return new self($result, 202);
    }
}
