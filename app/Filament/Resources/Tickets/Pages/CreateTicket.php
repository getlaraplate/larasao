<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Data\ChangeContext;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;
use Laraplate\SAO\Models\Project;
use Laraplate\SAO\Models\TicketType;
use Laraplate\SAO\Services\TicketCreationService;
use Override;

final class CreateTicket extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = TicketResource::class;

    /**
     * Creation is delegated rather than performed here.
     *
     * The key allocation and the opening status come from the domain services,
     * because the API and phase 2's automation open tickets too — and the module
     * forbids orchestration logic in a UI layer, which is what keeps the
     * headless mode real rather than aspirational.
     *
     * @param  array<string, mixed>  $data
     */
    #[Override]
    protected function handleRecordCreation(array $data): Model
    {
        $user = auth()->user();

        return app(TicketCreationService::class)->open(
            Project::query()->whereKey($data['project_id'])->firstOrFail(),
            TicketType::query()->whereKey($data['ticket_type_id'])->firstOrFail(),
            $data,
            $user === null
                ? ChangeContext::forAutomation('filament')
                : ChangeContext::forUser($user),
        );
    }
}
