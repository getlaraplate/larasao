<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Laraplate\SAO\Models\Signal;

/**
 * What {@see SignalIngestService::ingestOrCap()} did: the signal, and whether the per-group rate limit
 * dropped the occurrence (no occurrence row, no count, no census).
 */
final readonly class SignalIngestResult
{
    /**
     * The `IngestEvent` outcome of a delivery the rate limit dropped.
     */
    public const string OUTCOME_CAPPED = 'capped';

    public function __construct(
        public Signal $signal,
        public bool $capped,
    ) {}
}
