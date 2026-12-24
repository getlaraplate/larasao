<?php

declare(strict_types=1);

namespace Laraplate\SAO\Ingest;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Laraplate\SAO\Enums\Capability;
use Laraplate\SAO\Models\CorrelationRule;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\ProjectBinding;

/**
 * The ordered, inspectable ruleset that attaches an ingested event to a project.
 * Every correlation records which rule won (or that none did), so a misroute is
 * diagnosable rather than silent (§14). It stops at the first match, in order:
 * the operator rules in scope (priority, then id; recorded `rule:{id}`), the
 * built-in rule mapping a canonical `project_key` to a `Project.key_prefix`
 * (recorded `project_key`), and, on the driver path only, the connection's
 * single `logs` binding (recorded `binding`). The driver path never routes
 * outside the projects bound to the connection with `logs`: an operator rule or
 * a project key naming any other project does not match there.
 *
 * The environment is the winning rule's, else the payload's, else the event's
 * `server_host`, else none.
 */
final class CorrelationRuleset
{
    /**
     * @param  array<string, mixed>  $canonical
     * @return array{project: ?Project, rule: ?string, environment: ?string}
     */
    public function correlate(array $canonical, CorrelationScope $scope): array
    {
        return $this->forScope($scope)->correlate($canonical);
    }

    /**
     * Load the rules of a scope (and its `logs` bindings on the driver path)
     * once, to correlate many events of one delivery against them.
     */
    public function forScope(CorrelationScope $scope): ScopedCorrelationRuleset
    {
        return new ScopedCorrelationRuleset(
            array_values($this->rulesInScope($scope)->all()),
            $scope->logsBindingRequired ? $this->logsBindings($scope) : null,
        );
    }

    /**
     * @param  Builder<CorrelationRule>  $query
     * @return Builder<CorrelationRule>
     */
    private static function inScope(Builder $query, string $column, ?int $value): Builder
    {
        $query->whereNull($column);

        return $value === null ? $query : $query->orWhere($column, $value);
    }

    /**
     * @return Collection<int, CorrelationRule>
     */
    private function rulesInScope(CorrelationScope $scope): Collection
    {
        return CorrelationRule::query()
            ->with('project')
            ->active()
            ->where(static fn (Builder $query): Builder => self::inScope($query, 'connection_id', $scope->connectionId))
            ->where(static fn (Builder $query): Builder => self::inScope($query, 'source_profile_id', $scope->sourceProfileId))
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
    }

    /**
     * The connection's `logs` bindings, ignoring those of a deleted project: such a
     * binding neither counts against the single-binding route nor admits its project.
     *
     * @return list<ProjectBinding>
     */
    private function logsBindings(CorrelationScope $scope): array
    {
        return array_values(ProjectBinding::query()
            ->with('project')
            ->ofLiveProject()
            ->where('connection_id', $scope->connectionId)
            ->where('capability', Capability::Logs)
            ->get()
            ->all());
    }
}
