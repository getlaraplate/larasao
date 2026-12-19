<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Laraplate\SAO\Enums\CorrelationTarget;
use Laraplate\SAO\Models\CorrelationRule;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;

/**
 * The {@see CorrelationRuleset} with the rules of one scope, and on the driver
 * path the connection's `logs` bindings, already loaded: a delivery of many
 * events correlates each of them against the same snapshot instead of reading
 * the rules again per event. A project key resolved once is remembered for the
 * rest of the snapshot. The decision is the ruleset's, unchanged.
 */
final class ScopedCorrelationRuleset
{
    /**
     * The projects the `logs` bindings admit on the driver path; null on the profile path.
     *
     * @var list<int>|null
     */
    private readonly ?array $logsProjectIds;

    /**
     * @var array<string, Project|null>
     */
    private array $projectsByKey = [];

    /**
     * @param  list<CorrelationRule>  $rules  The active rules in scope, by priority then id.
     * @param  list<ProjectBinding>|null  $logsBindings  The live `logs` bindings on the driver path; null on the profile path.
     */
    public function __construct(
        private readonly array $rules,
        private readonly ?array $logsBindings,
    ) {
        $this->logsProjectIds = $logsBindings === null ? null : array_map(static fn (ProjectBinding $binding): int => (int) $binding->project_id, $logsBindings);
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array{project: ?Project, rule: ?string, environment: ?string}
     */
    public function correlate(array $canonical): array
    {
        $logsProjectIds = $this->logsProjectIds;

        foreach ($this->rules as $rule) {
            if ($logsProjectIds !== null && ! in_array($rule->project_id, $logsProjectIds, true)) {
                continue;
            }

            $value = $rule->target->valueFrom($canonical);

            if ($value === null || ! $rule->match->matches($rule->pattern, $value)) {
                continue;
            }

            if ($rule->project instanceof Project) {
                return $this->result($canonical, $rule->project, "rule:{$rule->id}", $rule->environment);
            }
        }

        $projectKey = CorrelationTarget::ProjectKey->valueFrom($canonical);

        if ($projectKey !== null) {
            $project = $this->projectByKey($projectKey);

            if ($project instanceof Project && ($logsProjectIds === null || in_array($project->id, $logsProjectIds, true))) {
                return $this->result($canonical, $project, 'project_key', null);
            }
        }

        if ($this->logsBindings !== null && count($this->logsBindings) === 1 && $this->logsBindings[0]->project instanceof Project) {
            return $this->result($canonical, $this->logsBindings[0]->project, 'binding', null);
        }

        return $this->result($canonical, null, null, null);
    }

    private function projectByKey(string $projectKey): ?Project
    {
        if (! array_key_exists($projectKey, $this->projectsByKey)) {
            $this->projectsByKey[$projectKey] = Project::query()->where('key_prefix', $projectKey)->first();
        }

        return $this->projectsByKey[$projectKey];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array{project: ?Project, rule: ?string, environment: ?string}
     */
    private function result(array $canonical, ?Project $project, ?string $rule, ?string $ruleEnvironment): array
    {
        return [
            'project' => $project,
            'rule' => $rule,
            'environment' => $ruleEnvironment ?? $this->fallbackEnvironment($canonical),
        ];
    }

    /**
     * @param  array<string, mixed>  $canonical
     */
    private function fallbackEnvironment(array $canonical): ?string
    {
        foreach (['environment', 'server_host'] as $field) {
            $value = $canonical[$field] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
