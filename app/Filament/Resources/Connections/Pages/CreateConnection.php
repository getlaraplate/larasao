<?php

declare(strict_types=1);

namespace Laraplate\SAO\Filament\Resources\Connections\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\SAO\Filament\Resources\Connections\ConnectionResource;
use Override;

final class CreateConnection extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ConnectionResource::class;
}
