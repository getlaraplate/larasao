<?php

declare(strict_types=1);

namespace Laraplate\SAO\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\SAO\Exceptions\RemoteUnavailableException;
use Laraplate\SAO\Models\Environment;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Services\FixPresenceService;

/**
 * Backfills fix presences: checks every environment of a project (or of every
 * project) against the project's fixes, synchronously, through
 * {@see FixPresenceService}. Known answers are not asked again and null answers
 * are retried, so rerunning it is safe.
 */
final class CheckFixPresenceCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sao:fix:check {project? : The project key prefix to scope to; omit to check them all}';

    /**
     * @var string
     */
    protected $description = 'Record whether each environment contains each fix; stops with FAILURE when the VCS call budget is spent, rerun after the wait it reports <fg=bright-red>(🎫 Laraplate\SAO)</fg=bright-red>';

    public function handle(FixPresenceService $service): int
    {
        $prefix = $this->argument('project');
        $scoped = is_string($prefix) && $prefix !== '';

        $project = $scoped ? Project::query()->where('key_prefix', $prefix)->first() : null;

        if ($scoped && ! $project instanceof Project) {
            $this->error("Project [{$prefix}] not found.");

            return self::FAILURE;
        }

        $written = 0;

        try {
            Environment::query()
                ->when($project instanceof Project, static fn (Builder $query): Builder => $query->where('project_id', $project?->getKey()))
                ->whereNotNull('current_commit')
                ->where('current_commit', '!=', '')
                ->orderBy('id')
                ->each(static function (Environment $environment) use ($service, &$written): void {
                    $written += $service->checkEnvironment($environment);
                });
        } catch (RemoteUnavailableException $exception) {
            $this->warn("Stopped, the VCS call budget is spent. Run the command again in {$exception->retryAfterSeconds} second(s); answers already stored are kept: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("{$written} fix presence row(s) written.");

        return self::SUCCESS;
    }
}
