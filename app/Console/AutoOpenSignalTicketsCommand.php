<?php

declare(strict_types=1);

namespace Laraplate\SAO\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Laraplate\SAO\Enums\SignalOpenOutcome;
use Laraplate\SAO\Enums\SignalState;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Signal;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Services\SignalTicketOpener;

/**
 * Opens a ticket for each open, unlinked signal that has reached the configured
 * occurrence threshold. Idempotent — a signal already carrying a ticket is
 * skipped — and safe to run repeatedly; the scheduled registration is gated by
 * `sao.signals.auto_open.enabled`, but the command itself always runs.
 */
final class AutoOpenSignalTicketsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sao:signals:auto-open {project? : The project name to scope to; omit to scan them all}';

    /**
     * @var string
     */
    protected $description = 'Open tickets from error signals that reached the occurrence threshold <fg=bright-red>(🎫 Laraplate\SAO)</fg=bright-red>';

    public function handle(SignalTicketOpener $opener): int
    {
        $threshold = max(1, (int) config('sao.signals.auto_open.min_occurrences', 1));

        $query = Signal::query()
            ->with('project')
            ->where('state', SignalState::Open)
            ->whereNull('ticket_id')
            ->where('occurrence_count', '>=', $threshold)
            ->whereHas('project', static function (Builder $project): Builder {
                return $project->where('is_active', true);
            });

        $name = $this->argument('project');

        if (is_string($name) && $name !== '') {
            $query->whereHas('project', static fn (Builder $project): Builder => $project->where('name', $name));
        }

        /** @var array<int, TicketType|null> $defaultTypes */
        $defaultTypes = [];
        $resolveDefaultType = static function (Project $project) use (&$defaultTypes): ?TicketType {
            $key = (int) $project->getKey();

            if (! array_key_exists($key, $defaultTypes)) {
                $defaultTypes[$key] = $project->defaultTicketType();
            }

            return $defaultTypes[$key];
        };

        $rows = [];

        $query->chunkById(200, function (Collection $signals) use ($opener, $resolveDefaultType, &$rows): void {
            foreach ($signals as $signal) {
                $result = $opener->open($signal, $resolveDefaultType);
                $ticket = $result['ticket'];

                $rows[] = [
                    (string) ($signal->project->name ?? $signal->project_id),
                    $signal->group_key,
                    (string) $signal->occurrence_count,
                    $result['outcome']->value,
                    $ticket?->key ?? '—',
                ];
            }
        });

        if ($rows === []) {
            $this->info('No signals eligible for auto-open.');

            return self::SUCCESS;
        }

        $this->table(['Project', 'Signal', 'Occurrences', 'Outcome', 'Ticket'], $rows);

        $opened = collect($rows)->filter(static fn (array $row): bool => $row[3] === SignalOpenOutcome::Opened->value)->count();
        $this->info("Opened {$opened} ticket(s).");

        return self::SUCCESS;
    }
}
