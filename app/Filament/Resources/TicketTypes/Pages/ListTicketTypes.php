<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\TicketTypes\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\SAO\Filament\Resources\TicketTypes\TicketTypeResource;
use Override;

final class ListTicketTypes extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = TicketTypeResource::class;
}
