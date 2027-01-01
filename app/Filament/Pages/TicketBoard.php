<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Pages;

use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Filament\Utils\HasPageForm;
use Laraplate\SAO\Data\BoardColumn;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Exceptions\TransitionNotAllowedException;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\Ticket;
use Laraplate\SAO\Models\TicketStatus;
use Laraplate\SAO\Services\TicketBoardService;
use Laraplate\SAO\Services\TicketQueryService;
use Laraplate\SAO\Services\WorkflowService;
use Override;
use UnitEnum;

/**
 * The per-project board. Columns and cards are a read model over
 * {@see TicketBoardService}; a card moves only through the transitions
 * {@see WorkflowService::availableTransitions()} allows, executed by
 * {@see WorkflowService::transition()} — the board is one more caller of the
 * single transition path, never an ACL or workflow bypass.
 *
 * @property-read array<string, mixed> $data
 */
final class TicketBoard extends Page
{
    use HasPageForm;

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public ?int $projectId = null;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedViewColumns;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'sao.navigation.ticketing';

    #[Override]
    protected static ?int $navigationSort = 10;

    #[Override]
    protected string $view = 'sao::filament.pages.ticket-board';

    /**
     * Per-request memo of the selected project, so columns and transitions share one lookup.
     */
    private ?Project $resolvedProject = null;

    public static function getSlug(?\Filament\Panel $panel = null): string
    {
        return 'sao/board';
    }

    #[Override]
    public static function canAccess(): bool
    {
        return PanelAbilities::may(ActionEnum::Select, Ticket::class)
            && PanelAbilities::may(ActionEnum::Select, Project::class);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('sao.pages.board');
    }

    public function mount(): void
    {
        $this->pageForm()->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('projectId')
                    ->label(__('sao.fields.project'))
                    ->options(Project::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->live()
                    ->afterStateUpdated(fn (mixed $state): ?int => $this->projectId = $state === null ? null : (int) $state)
                    ->placeholder(__('sao.help.chooseAProject')),
            ]);
    }

    /**
     * The board columns for the currently selected project, recomputed each
     * render so a move immediately reflects.
     *
     * @return Collection<int, BoardColumn>
     */
    public function columns(): Collection
    {
        $project = $this->currentProject();

        if (! $project instanceof Project) {
            return collect();
        }

        return app(TicketBoardService::class)->for($project);
    }

    /**
     * The moves each card menu offers, resolved once per render for the whole
     * project: `[ticket type id => [from status id => [to status id => label]]]`.
     * None to who may not move a ticket: {@see self::move()} asks the same.
     *
     * @return array<int, array<int, array<int, string>>>
     */
    public function transitionsByTypeAndStatus(): array
    {
        $project = $this->currentProject();

        return $project instanceof Project && PanelAbilities::may(ActionEnum::Update, Ticket::class) && PanelAbilities::may('transition', Ticket::class)
            ? app(TicketBoardService::class)->transitionsByTypeAndStatus($project)
            : [];
    }

    public function move(int $ticketId, int $toStatusId): void
    {
        $ticket = app(TicketQueryService::class)->visible()->find($ticketId);

        if (! $ticket instanceof Ticket) {
            Notification::make()->title(__('sao.messages.ticketNotFound'))->danger()->send();

            return;
        }

        abort_unless(PanelAbilities::may(ActionEnum::Update, $ticket) && $this->currentUser()->can('transition', $ticket), 403);

        $status = TicketStatus::query()->find($toStatusId);

        if (! $status instanceof TicketStatus) {
            Notification::make()->title(__('sao.messages.unknownStatus'))->danger()->send();

            return;
        }

        try {
            app(WorkflowService::class)->transition($ticket, $status, ChangeContext::forUser($this->currentUser()));
            Notification::make()->title("{$ticket->key} moved to {$status->name}.")->success()->send();
        } catch (TransitionNotAllowedException) {
            Notification::make()->title(__('sao.messages.moveNotAllowed'))->danger()->send();
        }
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('sao.pages.board');
    }

    private function currentProject(): ?Project
    {
        $projectId = $this->resolveProjectId();

        if ($projectId === null) {
            return null;
        }

        if ($projectId !== $this->resolvedProject?->getKey()) {
            $this->resolvedProject = Project::query()->find($projectId);
        }

        return $this->resolvedProject;
    }

    private function resolveProjectId(): ?int
    {
        $value = $this->projectId ?? ($this->data['projectId'] ?? null);

        return $value === null ? null : (int) $value;
    }

    private function currentUser(): \Laraplate\Core\Models\User
    {
        /** @var \Laraplate\Core\Models\User $user */
        return auth()->user();
    }
}
