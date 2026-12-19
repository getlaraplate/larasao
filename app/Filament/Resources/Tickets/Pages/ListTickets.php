<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Tickets\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\SAO\Filament\Resources\Tickets\TicketResource;
use Override;

final class ListTickets extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = TicketResource::class;
}
