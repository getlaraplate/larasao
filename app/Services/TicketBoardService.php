<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Laraplate\SAO\Data\BoardColumn;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Models\WorkflowTransition;

/**
 * The board read model: for one project, the ordered status columns each
 * carrying its visible tickets. It is a projection over what 1a/1b already
 * store — no board, column or card is persisted.
 */
final readonly class TicketBoardService
{
    public function __construct(private TicketQueryService $tickets) {}

    /**
     * Each column holds at most `sao.board.max_cards_per_column` tickets, oldest
     * first, and reports the real `total`.
     *
     * @return Collection<int, BoardColumn>
     */
    public function for(Project $project): Collection
    {
        $max = max(1, (int) config('sao.board.max_cards_per_column', 100));
        $statuses = TicketStatus::query()->orderBy('order_column')->orderBy('id')->get();

        $totals = $this->tickets->visible()
            ->where('project_id', $project->getKey())
            ->toBase()
            ->reorder()
            ->selectRaw('ticket_status_id, COUNT(*) as aggregate')
            ->groupBy('ticket_status_id')
            ->pluck('aggregate', 'ticket_status_id');

        $byStatus = $statuses->mapWithKeys(fn (TicketStatus $status): array => [
            $status->getKey() => (int) ($totals->get($status->getKey()) ?? 0) === 0
                ? new EloquentCollection
                : $this->tickets->visible()
                    ->where('project_id', $project->getKey())
                    ->where('ticket_status_id', $status->getKey())
                    ->orderBy('id')
                    ->limit($max)
                    ->get(),
        ]);

        (new EloquentCollection($byStatus->flatten(1)->all()))->load(['type', 'assignee', 'labels']);

        return $statuses
            ->map(static fn (TicketStatus $status): BoardColumn => new BoardColumn(
                $status,
                $byStatus->get($status->getKey())->values(),
                (int) ($totals->get($status->getKey()) ?? 0),
            ))
            ->values();
    }

    /**
     * The moves the workflow allows, resolved once per ticket type and status
     * instead of once per card: `[ticket type id => [from status id => [to status id => label]]]`.
     * A project-level scheme override wins over the type's own scheme, as in
     * {@see WorkflowService::schemeFor()}.
     *
     * @return array<int, array<int, array<int, string>>>
     */
    public function transitionsByTypeAndStatus(Project $project): array
    {
        $overrides = $project->ticketTypes()->get()
            ->mapWithKeys(static fn (TicketType $type): array => [$type->getKey() => $type->pivot->workflow_scheme_id]);

        $schemeByType = TicketType::query()->get()
            ->mapWithKeys(static fn (TicketType $type): array => [
                $type->getKey() => (int) ($overrides->get($type->getKey()) ?? $type->workflow_scheme_id),
            ]);

        $transitions = WorkflowTransition::query()
            ->whereIn('workflow_scheme_id', $schemeByType->unique()->values()->all())
            ->whereNotNull('from_status_id')
            ->orderBy('id')
            ->get()
            ->groupBy('workflow_scheme_id');

        $map = [];

        foreach ($schemeByType as $typeId => $schemeId) {
            foreach ($transitions->get($schemeId, []) as $transition) {
                $map[(int) $typeId][(int) $transition->from_status_id][(int) $transition->to_status_id] = $transition->label;
            }
        }

        return $map;
    }
}
