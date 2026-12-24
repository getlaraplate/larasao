<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\TicketTypes\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\TicketTypes\TicketTypeResource;
use Override;

final class CreateTicketType extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = TicketTypeResource::class;
}
