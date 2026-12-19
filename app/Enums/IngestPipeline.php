<?php

declare(strict_types=1);

namespace Laraplate\SAO\Enums;

/**
 * Which ingest path recorded an `IngestEvent`. Reprocessing replays an event
 * through the path that recorded it, so the marker decides what can be replayed:
 * the pipelines that turn a payload into a signal. A `delivery` is a push webhook
 * as received, before its job splits it into the events of the `logs`, `deploy`
 * or `code` pipeline: it is never replayed as an event itself, reprocessing it
 * queues its job again.
 */
enum IngestPipeline: string
{
    case Profile = 'profile';
    case Logs = 'logs';
    case Deploy = 'deploy';
    case Code = 'code';
    case Delivery = 'delivery';

    public static function validationRule(): string
    {
        return 'in:' . implode(',', self::values());
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isReprocessable(): bool
    {
        return match ($this) {
            self::Profile, self::Logs, self::Delivery => true,
            self::Deploy, self::Code => false,
        };
    }
}
