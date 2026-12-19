<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets\Pages;

use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Utils\GuardsAgainstStaleRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;
use Override;

final class EditTicket extends EditRecord
{
    use GuardsAgainstStaleRecord;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = TicketResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
