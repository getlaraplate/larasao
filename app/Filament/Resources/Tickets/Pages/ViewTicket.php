<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Exceptions\TransitionNotAllowedException;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Models\WorkflowTransition;
use Laraplate\SAO\Services\WorkflowService;
use Override;
use RuntimeException;

final class ViewTicket extends ViewRecord
{
    #[Override]
    protected static string $resource = TicketResource::class;

    /**
     * The page asks which moves are legal; it never works them out itself. The
     * same service answers for the API and for phase 2's automation, so a rule
     * enforced only here would not be a rule at all.
     *
     * @return array<int, Action>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        $workflow = app(WorkflowService::class);

        $transitions = $workflow->availableTransitions($this->ticket())
            ->map(fn (WorkflowTransition $transition): Action => Action::make("transition_{$transition->id}")
                ->label($transition->label)
                ->requiresConfirmation()
                ->authorize(static fn (Ticket $record): bool => PanelAbilities::may(ActionEnum::Update, $record) && (auth()->user()?->can('transition', $record) ?? false))
                ->action(function () use ($transition, $workflow): void {
                    $user = auth()->user();

                    if ($user === null) {
                        return;
                    }

                    try {
                        $workflow->transition(
                            $this->ticket(),
                            TicketStatus::findOrFail($transition->to_status_id),
                            ChangeContext::forUser($user),
                        );
                    } catch (TransitionNotAllowedException $exception) {
                        // The service is the authority, so a refusal is reported
                        // rather than pre-empted by hiding the action.
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }))
            ->all();

        return [...$transitions, EditAction::make()];
    }

    private function ticket(): Ticket
    {
        $record = $this->getRecord();

        if (! $record instanceof Ticket) {
            throw new RuntimeException('The ticket view page was opened without a ticket.');
        }

        return $record;
    }
}
