<?php

declare(strict_types=1);

namespace Laraplate\SAO\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Laraplate\SAO\Enums\ClosureAction;
use Laraplate\SAO\Enums\StatusCategory;
use Laraplate\SAO\Models\ClosurePolicy;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Services\ClosureCoordinator;

/**
 * Evaluates active closure policies over each project's non-terminal tickets and
 * either proposes or (when `sao.closure.auto_close.enabled` is on) applies a
 * satisfied close, through {@see ClosureCoordinator}. The activation surface for
 * evidence-based closure; safe to run repeatedly (closure is audited and, when
 * off, never changes a ticket's state).
 */
final class RunClosureCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sao:closure:run
        {project? : The project name to scope to; omit to scan them all}
        {--env= : The reporting environment to judge recurrence/deploy conditions against}';

    /**
     * @var string
     */
    protected $description = 'Evaluate closure policies over non-terminal tickets (propose, or auto-close when enabled) <fg=bright-red>(🎫 Laraplate\SAO)</fg=bright-red>';

    public function handle(ClosureCoordinator $coordinator): int
    {
        $reportingEnvironment = $this->option('env');
        $env = is_string($reportingEnvironment) && $reportingEnvironment !== '' ? $reportingEnvironment : null;

        $policiesByProject = ClosurePolicy::query()->where('is_active', true)->get()->groupBy('project_id');

        $query = Ticket::query()
            ->with(['project', 'status'])
            ->whereIn('project_id', $policiesByProject->keys()->all())
            ->whereHas('status', static fn (Builder $status): Builder => $status->whereNotIn('category', [
                StatusCategory::Closed->value,
                StatusCategory::Rejected->value,
            ]));

        $name = $this->argument('project');

        if (is_string($name) && $name !== '') {
            $query->whereHas('project', static fn (Builder $project): Builder => $project->where('name', $name));
        }

        $evaluated = 0;
        $proposed = 0;
        $closed = 0;

        $query->chunkById(200, function (Collection $tickets) use ($coordinator, $env, $policiesByProject, &$evaluated, &$proposed, &$closed): void {
            $evaluated += $tickets->count();

            foreach ($coordinator->forTickets($tickets, $env, $policiesByProject) as $audit) {
                $audit->action === ClosureAction::Close ? $closed++ : $proposed++;
            }
        });

        $this->info("Closure evaluated {$evaluated} ticket(s): {$closed} closed, {$proposed} proposed.");

        return self::SUCCESS;
    }
}
