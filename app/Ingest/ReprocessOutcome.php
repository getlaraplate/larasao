<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Laraplate\SAO\Enums\IngestStatus;

/**
 * What reprocessing one {@see \Laraplate\SAO\Models\IngestEvent} did, or on a dry
 * run would do: the status before and after, the rule that won (if any), and
 * whether the row was written. An ineligible event comes back unchanged with
 * `applied` false; a dry run always has `applied` false. For a push delivery,
 * `requeue` says its job is (or on a dry run would be) queued again: `applied`
 * false with `requeue` true outside a dry run means a job was already queued or
 * running for it, so none was added.
 */
final readonly class ReprocessOutcome
{
    public function __construct(
        public int $eventId,
        public IngestStatus $before,
        public IngestStatus $after,
        public ?string $winningRule,
        public bool $applied,
        public bool $requeue = false,
    ) {}
}
