<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\TicketStatuses\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\TicketStatuses\TicketStatusResource;
use Override;

final class CreateTicketStatus extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = TicketStatusResource::class;
}
